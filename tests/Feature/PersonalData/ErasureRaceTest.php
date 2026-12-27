<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\PersonalData;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Contacts\Application\Services\OrganizationArchiveServiceInterface;
use Modules\Contacts\Domain\Enums\InteractionKind;
use Modules\Contacts\Domain\Exceptions\ChangedMeanwhileException;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\PersonalData\ContactsEraser;
use Modules\Contacts\Infrastructure\PersonalData\PeoplePersonalDataSource;
use Modules\Contacts\Infrastructure\PersonalData\TeamPersonalDataSource;
use Modules\Contacts\Infrastructure\Privacy\ArchivedPeopleRetention;
use Modules\Contacts\Infrastructure\Services\ContactsWriter;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * An erasure and somebody saving at the same time, on two real connections (PostgreSQL only: SQLite
 * has no row locks). Whoever comes second waits (it gives up after a moment, which proves it waited)
 * and then works on what the first one committed (contacts#29).
 *
 * What both see is committed by the second connection and deleted at the end. The test's own
 * connection stays in its usual transaction.
 */
final class ErasureRaceTest extends ModuleTestCase
{
    private const string SECOND = 'contacts_race';

    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    private string $shop;

    private string $marta;

    private string $entry;

    private string $manager;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
        [$this->shop, $this->marta, $this->entry, $this->manager] = array_map(static fn (): string => (string) Str::uuid(), range(1, 4));
        $this->second()->table('users')->insert(['id' => $this->manager, 'name' => 'Luis Gómez', 'email' => "{$this->manager}@example.test", 'password' => 'x']);
        $this->second()->table('contacts_organizations')->insert(['id' => $this->shop, 'name' => 'Tienda', 'type' => 'shop']);
        $this->second()->table('contacts_people')->insert(['id' => $this->marta, 'organization_id' => $this->shop, 'name' => 'Marta García', 'email' => $this->email()]);
        $this->second()->table('contacts_interactions')->insert(['id' => $this->entry, 'organization_id' => $this->shop, 'occurred_on' => '2026-11-10', 'kind' => 'call', 'body' => 'Marta está de baja', 'person_id' => $this->marta]);

        // Once the test's own transaction is undone, which holds locks on these rows until then
        $this->beforeApplicationDestroyed(function (): void {
            $second = $this->second();
            while ($second->transactionLevel() > 0) {
                $second->rollBack();
            }
            $second->table('contacts_organizations')->where('id', $this->shop)->delete();
            $second->table('users')->where('id', $this->manager)->delete();
            DB::purge(self::SECOND);
        });
    }

    public function test_an_erasure_waits_for_whoever_is_saving_an_entry(): void
    {
        $this->second()->beginTransaction();
        $this->second()->table('contacts_interactions')->where('id', $this->entry)->update(['body' => 'Marta ya ha vuelto']);

        $this->assertWaits($this->eraseMarta(...));

        $this->second()->commit();
        $this->eraseMarta();
        $this->assertSame('', DB::table('contacts_interactions')->where('id', $this->entry)->value('body'));
    }

    public function test_whoever_saves_an_entry_waits_for_the_erasure_and_saves_nothing(): void
    {
        $entry = InteractionModel::query()->findOrFail($this->entry);
        $read = $entry->fingerprint();
        $save = fn () => app(ContactsWriter::class)->update($entry, ['body' => 'Marta García dice que sí'], $read);
        $this->beginErasure();

        $this->assertWaits($save);

        $this->second()->commit();
        $this->assertRefused($save);
        $this->assertSame('', DB::table('contacts_interactions')->where('id', $this->entry)->value('body'));
    }

    public function test_a_card_changed_while_it_was_being_looked_for_is_looked_for_again(): void
    {
        $changed = false;
        DB::connection()->listen(function (QueryExecuted $query) use (&$changed): void {
            if ($changed || ! str_contains($query->sql, 'for no key update')) {
                return;
            }

            // Between the first look and holding the card
            $changed = true;
            $this->second()->table('contacts_people')->where('id', $this->marta)->update(['phone' => '612345678']);
            $this->second()->table('contacts_agreements')->insert(['id' => (string) Str::uuid(), 'organization_id' => $this->shop, 'title' => 'Descuento', 'kind' => 'discount', 'conditions' => 'Llamar al 612 345 678']);
        });

        $this->eraseMarta();

        $this->assertTrue($changed);
        $this->assertSame('Llamar al [dato retirado]', DB::table('contacts_agreements')->where('organization_id', $this->shop)->value('conditions'));
    }

    /**
     * Two erasures, or one and the deletion of an organization, never wait for each other: whatever is
     * still to be held always comes after what is already held.
     */
    public function test_rows_are_always_held_in_the_same_order(): void
    {
        $user = UserModel::factory()->create();
        $shops = [];
        foreach (['Uno', 'Dos', 'Tres'] as $name) {
            $shop = OrganizationModel::query()->create(['name' => $name, 'type' => 'shop', 'notes' => 'Con Marta García']);
            $agreement = $shop->agreements()->create(['title' => 'De Marta García', 'kind' => 'other', 'responsible_id' => $user->id]);
            $shop->agreements()->create(['title' => 'Descuento', 'kind' => 'discount', 'responsible_id' => $user->id]);
            $shop->interactions()->create(['occurred_on' => '2026-11-10', 'kind' => 'call', 'body' => 'Sin nadie', 'author_id' => $user->id, 'agreement_id' => $agreement->id]);
            $shop->people()->create(['name' => "Otra {$name}", 'notes' => 'Amiga de Marta García']);
            $shop->links()->create(['record_type' => 'core.event', 'record_id' => $name, 'created_by' => $user->id]);
            $shops[] = $shop;
        }

        $subject = PersonalDataSubject::forAccount((string) $user->id, $this->email());
        $this->assertHeldInOrder(static fn () => DB::transaction(static function () use ($subject): void {
            app(PeoplePersonalDataSource::class)->eraseFor($subject);
            app(TeamPersonalDataSource::class)->eraseFor($subject);
        }));

        $this->assertSame('Con [dato retirado]', $shops[2]->refresh()->notes);
    }

    /** Nor do all the people of an archived one, though each is named in other rows (contacts#57) */
    public function test_the_rows_of_all_the_people_of_an_archived_organization_are_held_in_that_order_too(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $people = ['Luis Gómez', 'Ana Ruiz', 'Eva Sanz'];
        $archived = OrganizationModel::query()->create(['name' => 'Cerrada', 'type' => 'shop', 'phone' => '910000000 / 699111222']);
        $inUse = [];

        foreach ($people as $index => $name) {
            // Somebody else with the address, who is marked when each goes, and texts that name them
            $shop = OrganizationModel::query()->create(['name' => "Tienda {$index}", 'type' => 'shop', 'notes' => "Con {$name}"]);
            $shop->people()->create(['name' => "Persona {$index}", 'email' => "comun-{$index}@example.test", 'notes' => 'Antes con '.$people[2 - $index]]);
            $shop->agreements()->create(['title' => "De {$name}", 'kind' => 'other']);
            $shop->interactions()->create(['occurred_on' => '2026-11-10', 'kind' => 'call', 'body' => 'Dice 910000000']);
            $inUse[] = $shop;
        }

        foreach ($people as $index => $name) {
            $archived->people()->create(['name' => $name, 'email' => "comun-{$index}@example.test", 'phone' => $index === 0 ? '910000000 / 699111222' : '910000000']);
        }

        DB::table('contacts_organizations')->where('id', $archived->id)->update(['status' => 'archived', 'last_movement_at' => '2015-01-01 10:00:00']);
        $eraser = app(ContactsEraser::class);

        $this->assertHeldInOrder(function () use ($eraser, $archived): void {
            $this->assertCount(3, $eraser->eraseArchived($archived->refresh(), app(ArchivedPeopleRetention::class)));
        });

        $this->assertSame('910000000', $archived->refresh()->phone);
        $this->assertSame(0, $archived->people()->count());
        foreach ($inUse as $shop) {
            $this->assertSame('Con [dato retirado]', $shop->refresh()->notes);
            $this->assertSame('De [dato retirado]', $shop->agreements()->firstOrFail()->title);
            $this->assertSame('Antes con [dato retirado]', $shop->people()->firstOrFail()->notes);
        }
    }

    public function test_no_entry_is_added_with_somebody_who_is_going(): void
    {
        $add = fn () => app(ContactsWriter::class)->create(new InteractionModel([
            'organization_id' => $this->shop,
            'occurred_on' => '2026-11-11',
            'kind' => InteractionKind::Call,
            'body' => 'Marta García dice que sí',
            'person_id' => $this->marta,
        ]));
        $this->beginErasure();

        $this->assertWaits($add);

        $this->second()->commit();
        $this->assertRefused($add);
        $this->assertSame(1, DB::table('contacts_interactions')->where('organization_id', $this->shop)->count());
    }

    public function test_nobody_is_made_responsible_while_their_account_is_anonymized(): void
    {
        $agreement = new AgreementModel(['organization_id' => $this->shop, 'title' => 'Descuento', 'kind' => 'discount', 'responsible_id' => $this->manager]);
        $this->second()->beginTransaction();
        $this->second()->table('users')->where('id', $this->manager)->update(['anonymized_at' => '2026-11-10 10:00:00']);

        $this->assertWaits(fn () => app(ContactsWriter::class)->create($agreement));

        $this->second()->commit();
        app(ContactsWriter::class)->create($agreement);
        $this->assertNull($agreement->refresh()->responsible_id);
    }

    public function test_the_erasure_of_an_archived_organization_waits_for_whoever_is_writing_a_note(): void
    {
        $this->archiveLongAgo();
        $this->onSecond(fn () => app(ContactsWriter::class)->create(new InteractionModel([
            'organization_id' => $this->shop,
            'occurred_on' => now()->format('Y-m-d'),
            'kind' => InteractionKind::Call,
            'body' => 'Vuelven a abrir',
        ])));

        $this->assertWaits($this->eraseArchived(...));

        $this->second()->commit();
        $this->assertFalse($this->eraseArchived());
        $this->assertDatabaseHas('contacts_people', ['id' => $this->marta]);
    }

    public function test_the_erasure_of_an_archived_organization_waits_for_whoever_is_adding_somebody(): void
    {
        $this->archiveLongAgo();
        $this->onSecond(fn () => app(ContactsWriter::class)->create(new PersonModel(['organization_id' => $this->shop, 'name' => 'Luis Gómez'])));

        $this->assertWaits($this->eraseArchived(...));

        $this->second()->commit();
        $this->assertFalse($this->eraseArchived());
        $this->assertDatabaseHas('contacts_people', ['id' => $this->marta]);
    }

    public function test_the_erasure_of_an_archived_organization_waits_for_whoever_uses_it_again(): void
    {
        $this->archiveLongAgo();
        $this->onSecond(fn () => app(OrganizationArchiveServiceInterface::class)->unarchive(OrganizationModel::query()->findOrFail($this->shop)));

        $this->assertWaits($this->eraseArchived(...));

        $this->second()->commit();
        $this->assertFalse($this->eraseArchived());
        $this->assertDatabaseHas('contacts_people', ['id' => $this->marta]);
    }

    /** Either all of it or nothing: never an organization in use again without half of its details */
    public function test_using_it_again_first_leaves_every_detail_of_the_organization(): void
    {
        $this->archiveLongAgo();
        $this->second()->table('contacts_organizations')->where('id', $this->shop)->update(['email' => $this->email(), 'phone' => '910000000 / 612345678']);
        $this->second()->table('contacts_people')->where('id', $this->marta)->update(['phone' => '612345678']);
        $unarchive = fn () => app(OrganizationArchiveServiceInterface::class)->unarchive(OrganizationModel::query()->findOrFail($this->shop));
        $this->onSecond($unarchive);
        $this->assertWaits($this->eraseArchived(...));

        $this->second()->commit();

        $this->assertFalse($this->eraseArchived());
        $this->assertDatabaseHas('contacts_organizations', ['id' => $this->shop, 'status' => 'active', 'email' => $this->email(), 'phone' => '910000000 / 612345678']);
        $this->assertDatabaseHas('contacts_people', ['id' => $this->marta, 'phone' => '612345678']);
    }

    public function test_using_it_again_waits_for_the_erasure_and_finds_it_done(): void
    {
        $this->archiveLongAgo();
        $this->second()->table('contacts_organizations')->where('id', $this->shop)->update(['email' => $this->email(), 'phone' => '910000000 / 612345678']);
        $this->second()->table('contacts_people')->where('id', $this->marta)->update(['phone' => '612345678']);
        $organization = OrganizationModel::query()->findOrFail($this->shop);
        $this->onSecond($this->eraseArchived(...));
        $this->assertWaits(fn () => app(OrganizationArchiveServiceInterface::class)->unarchive(OrganizationModel::query()->findOrFail($this->shop)));

        $this->second()->commit();
        // Read before the erasure, as the page that was open: only its status is written
        app(OrganizationArchiveServiceInterface::class)->unarchive($organization);

        $this->assertDatabaseHas('contacts_organizations', ['id' => $this->shop, 'status' => 'active', 'email' => null, 'phone' => '910000000']);
        $this->assertDatabaseMissing('contacts_people', ['id' => $this->marta]);
    }

    public function test_the_people_of_an_organization_archived_long_ago_go(): void
    {
        $this->archiveLongAgo();

        $this->assertTrue($this->eraseArchived());
        $this->assertDatabaseMissing('contacts_people', ['id' => $this->marta]);
    }

    /** Both write down in the organization that something happened: neither may end up refused */
    public function test_two_people_writing_notes_at_once_wait_for_each_other(): void
    {
        $this->archiveLongAgo();
        $write = fn () => app(ContactsWriter::class)->create(new InteractionModel([
            'organization_id' => $this->shop,
            'occurred_on' => now()->format('Y-m-d'),
            'kind' => InteractionKind::Call,
            'body' => 'Siguen cerrados',
        ]));
        $this->onSecond($write);

        $this->assertWaits($write);

        $this->second()->commit();
        $write();
        $this->assertSame(3, DB::table('contacts_interactions')->where('organization_id', $this->shop)->count());
    }

    /** What the panel has just written is looked at too, and nothing that was read before it (contacts#57) */
    public function test_the_erasure_of_an_archived_organization_waits_for_whoever_is_changing_its_telephones(): void
    {
        $this->archiveLongAgo();
        $this->addLuis();
        $this->onSecond(function (): void {
            $shop = OrganizationModel::query()->findOrFail($this->shop);
            app(ContactsWriter::class)->update($shop, ['phone' => '910000000 / 699111222'], $shop->fingerprint());
        });

        $this->assertWaits($this->eraseArchived(...));

        $this->second()->commit();
        $this->assertTrue($this->eraseArchived());
        $this->assertDatabaseHas('contacts_organizations', ['id' => $this->shop, 'phone' => '910000000']);
        $this->assertSame(0, DB::table('contacts_people')->where('organization_id', $this->shop)->count());
    }

    public function test_the_erasure_of_an_archived_organization_waits_for_whoever_is_changing_any_of_its_cards(): void
    {
        $this->archiveLongAgo();
        $luis = $this->addLuis();
        $this->second()->table('contacts_organizations')->where('id', $this->shop)->update(['phone' => '910000000 / 633444555']);
        $this->onSecond(static function () use ($luis): void {
            $card = PersonModel::query()->findOrFail($luis);
            app(ContactsWriter::class)->update($card, ['phone' => '910000000 / 633444555'], $card->fingerprint());
        });

        $this->assertWaits($this->eraseArchived(...));

        $this->second()->commit();
        $this->assertTrue($this->eraseArchived());
        $this->assertDatabaseHas('contacts_organizations', ['id' => $this->shop, 'phone' => '910000000']);
    }

    public function test_whoever_changes_an_archived_organization_or_its_cards_waits_for_the_erasure_and_saves_nothing(): void
    {
        $this->archiveLongAgo();
        $luis = $this->addLuis();
        $this->second()->table('contacts_organizations')->where('id', $this->shop)->update(['phone' => '910000000 / 699111222']);
        $shop = OrganizationModel::query()->findOrFail($this->shop);
        $card = PersonModel::query()->findOrFail($luis);
        [$readShop, $readCard] = [$shop->fingerprint(), $card->fingerprint()];
        $saves = [
            static fn () => app(ContactsWriter::class)->update($shop, ['phone' => '910000000 / 699111222 / 920000000'], $readShop),
            static fn () => app(ContactsWriter::class)->update($card, ['phone' => '699111222'], $readCard),
        ];
        $this->onSecond($this->eraseArchived(...));

        foreach ($saves as $save) {
            $this->assertWaits($save);
        }

        $this->second()->commit();
        foreach ($saves as $save) {
            $this->assertRefused($save);
        }
        $this->assertDatabaseHas('contacts_organizations', ['id' => $this->shop, 'phone' => '910000000']);
    }

    public function test_the_erasure_of_an_archived_organization_and_one_on_request_wait_for_each_other(): void
    {
        $this->archiveLongAgo();
        $luis = $this->addLuis();
        $this->beginErasure();

        $this->assertWaits($this->eraseArchived(...));

        $this->second()->commit();
        $this->assertSame([$luis], DB::table('contacts_people')->where('organization_id', $this->shop)->pluck('id')->all());
        $this->onSecond($this->eraseArchived(...));
        $this->assertWaits(fn () => DB::transaction(static fn () => app(PeoplePersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail("luis-{$luis}@example.test"))));

        $this->second()->commit();
        $this->assertSame(0, DB::table('contacts_people')->where('organization_id', $this->shop)->count());
    }

    private function addLuis(): string
    {
        $id = (string) Str::uuid();
        $this->second()->table('contacts_people')->insert(['id' => $id, 'organization_id' => $this->shop, 'name' => 'Luis Gómez', 'email' => "luis-{$id}@example.test", 'phone' => '910000000 / 699111222']);
        $this->second()->table('contacts_people')->where('id', $this->marta)->update(['phone' => '910000000']);

        return $id;
    }

    /**
     * @param  Closure(): mixed  $erase
     */
    private function assertHeldInOrder(Closure $erase): void
    {
        $order = ['contacts_organizations', 'contacts_people', 'contacts_agreements', 'contacts_interactions', 'contacts_links'];
        $held = [];
        $last = -1;
        $outOfOrder = [];
        $releases = 0;
        Event::listen(static function (TransactionRolledBack $event) use (&$held, &$last, &$releases): void {
            $held = [];
            $last = -1;
            $releases++;
        });
        DB::connection()->listen(static function (QueryExecuted $query) use (&$held, &$last, &$outOfOrder, $order): void {
            if (preg_match('/from "(contacts_\w+)".* for (?:no key )?update$/', $query->sql, $match) !== 1) {
                return;
            }

            $rank = (int) array_search($match[1], $order, true);
            $new = array_diff(array_map(strval(...), $query->bindings), $held);

            // Nor the same table twice: its rows are held by id
            if ($new !== [] && $rank <= $last) {
                $outOfOrder[] = $query->sql;
            }

            $held = [...$held, ...$new];
            $last = $new === [] ? $last : max($last, $rank);
        });

        $erase();

        $this->assertSame([], $outOfOrder);
        $this->assertGreaterThan(0, $releases);
    }

    /** With its only note as old, so nothing but what the second connection does puts it off */
    private function archiveLongAgo(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->second()->table('contacts_organizations')->where('id', $this->shop)->update(['status' => 'archived', 'last_movement_at' => '2015-01-01 10:00:00']);
        $this->second()->table('contacts_interactions')->where('id', $this->entry)->update(['occurred_on' => '2015-01-01']);
    }

    private function eraseArchived(): bool
    {
        return app(ContactsEraser::class)->eraseArchived(OrganizationModel::query()->findOrFail($this->shop), app(ArchivedPeopleRetention::class)) !== [];
    }

    private function email(): string
    {
        return "marta-{$this->marta}@example.test";
    }

    private function second(): Connection
    {
        return DB::connection(self::SECOND);
    }

    private function eraseMarta(): void
    {
        DB::transaction(fn () => app(PeoplePersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail($this->email())));
    }

    /** By the second connection, which holds what it changed until it commits */
    private function beginErasure(): void
    {
        $this->onSecond(fn () => app(PeoplePersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail($this->email())));
    }

    /**
     * @param  Closure(): mixed  $work
     */
    private function onSecond(Closure $work): void
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::SECOND);

        try {
            $this->second()->beginTransaction();
            $work();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    /**
     * @param  Closure(): mixed  $attempt
     */
    private function assertWaits(Closure $attempt): void
    {
        try {
            DB::transaction(function () use ($attempt): void {
                DB::statement("SET LOCAL lock_timeout = '300ms'");
                $attempt();
            });
            $this->fail('It did not wait.');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode());
        }

        DB::statement('SET LOCAL lock_timeout = 0');
    }

    /**
     * @param  Closure(): mixed  $save
     */
    private function assertRefused(Closure $save): void
    {
        try {
            $save();
            $this->fail('It was saved.');
        } catch (ChangedMeanwhileException) {
            // What the form shows is no longer there
        }
    }
}
