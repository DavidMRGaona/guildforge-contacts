<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\Console;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Enums\RetentionUnit;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\PendingCommand;
use Mockery;
use Modules\Contacts\Application\Services\OrganizationArchiveServiceInterface;
use Modules\Contacts\Console\Commands\EraseArchivedPeopleCommand;
use Modules\Contacts\Domain\Exceptions\ArchivedPeopleNotErasedException;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\PersonalData\PeoplePersonalDataSource;
use Modules\Contacts\Infrastructure\Privacy\ArchivedPeopleRetention;
use Modules\Contacts\Infrastructure\Services\ContactsWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\Support\SystemErrors\InteractsWithSystemErrors;
use Tests\Support\Time\UsesUtcStorage;
use Throwable;

/**
 * The people of an archived organization go once the period of «Privacidad» is over, never before
 * (contacts#37). The organization, its agreements and its links stay.
 */
final class EraseArchivedPeopleCommandTest extends ModuleTestCase
{
    use InteractsWithSystemErrors;
    use UsesUtcStorage;

    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    private OrganizationModel $shop;

    private PersonModel $marta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->app->make(Kernel::class)->registerCommand($this->app->make(EraseArchivedPeopleCommand::class));
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());

        $this->travelToDisplay('2027-01-10 12:00');
        $this->shop = OrganizationModel::query()->create(['name' => 'Tienda', 'type' => 'shop', 'email' => 'tienda@example.test', 'notes' => 'Preguntar a Marta García']);
        $this->marta = $this->shop->people()->create(['name' => 'Marta García', 'email' => 'marta@example.test', 'phone' => '612345678']);
        $this->shop->interactions()->create(['occurred_on' => '2027-01-09', 'kind' => 'call', 'body' => 'Marta está de baja', 'person_id' => $this->marta->id]);
        $this->shop->agreements()->create(['title' => 'Descuento', 'kind' => 'discount', 'conditions' => 'Llamar al 612 345 678']);
        $this->shop->links()->create(['record_type' => 'core.event', 'record_id' => 'uno']);
    }

    public function test_the_people_go_and_the_organization_stays(): void
    {
        $this->archiveOn('2027-03-03 23:30');
        $this->travelToDisplay('2029-03-04 03:30');

        $this->eraseArchived()->assertSuccessful()->run();

        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame('Preguntar a [dato retirado]', $this->shop->refresh()->notes);
        $this->assertSame('tienda@example.test', $this->shop->email);
        $this->assertSame('', $this->shop->interactions()->firstOrFail()->body);
        $this->assertSame('Llamar al [dato retirado]', $this->shop->agreements()->firstOrFail()->conditions);
        $this->assertSame(1, $this->shop->links()->count());
    }

    /**
     * What happened last, and the first night they go: the whole day counts, in the display zone.
     *
     * @return iterable<string, array{string, array{string, string}|null, string}>
     */
    public static function clocks(): iterable
    {
        yield 'archived late in the day' => ['2027-03-03 23:30', null, '2029-03-04'];
        yield 'archived early in the day' => ['2027-03-03 00:10', null, '2029-03-04'];
        yield 'a note after archiving' => ['2027-03-03 12:00', ['2027-06-15 10:00', '2027-06-15'], '2029-06-16'];
        yield 'an old conversation written later' => ['2027-03-03 12:00', ['2027-06-15 10:00', '2027-02-01'], '2029-06-16'];
        yield 'a day still to come counts as the one it was written' => ['2027-03-03 12:00', ['2027-03-04 10:00', '2206-06-20'], '2029-03-05'];
        yield 'a day still to come from before archiving' => ['2027-03-03 12:00', ['2027-02-15 10:00', '2206-06-20'], '2029-03-04'];
        yield 'a note before archiving' => ['2027-03-03 12:00', ['2027-02-15 10:00', '2027-02-15'], '2029-03-04'];
        yield 'a leap day' => ['2028-02-29 12:00', null, '2030-03-01'];
    }

    /**
     * @param  array{string, string}|null  $note  when it was written and the day it says
     */
    #[DataProvider('clocks')]
    public function test_it_counts_from_the_archiving_or_the_last_note_whichever_is_later(string $archivedAt, ?array $note, string $firstNight): void
    {
        $this->archiveOn($archivedAt);

        if ($note !== null) {
            $this->travelToDisplay($note[0]);
            $this->shop->interactions()->create(['occurred_on' => $note[1], 'kind' => 'email', 'body' => 'Nada nuevo']);
        }

        $this->travelToDisplay(CarbonImmutable::parse($firstNight)->subDay()->format('Y-m-d').' 23:59');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 1);

        $this->travelToDisplay("{$firstNight} 00:01");
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 0);
    }

    /** What somebody has just written never goes the next night */
    public function test_somebody_added_starts_the_count_again_for_all(): void
    {
        $this->archiveOn('2027-03-03 12:00');
        $this->travelToDisplay('2029-03-10 12:00');
        $this->shop->people()->create(['name' => 'Luis Gómez']);

        $this->travelToDisplay('2031-03-10 23:59');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 2);

        $this->travelToDisplay('2031-03-11 00:01');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 0);
    }

    /**
     * What is taken away never brings the erasure forward, let alone to that same night.
     *
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function removals(): iterable
    {
        yield 'the last note' => [static function (self $test): void {
            $test->shop->interactions()->orderByDesc('created_at')->firstOrFail()->delete();
        }];
        yield 'the last person' => [static function (self $test): void {
            app(ContactsWriter::class)->deletePerson($test->shop->people()->where('name', 'Luis Gómez')->firstOrFail(), false);
        }];
        yield 'the last person, from every text' => [static function (self $test): void {
            app(ContactsWriter::class)->deletePerson($test->shop->people()->where('name', 'Luis Gómez')->firstOrFail(), true);
        }];
        yield 'the last person, who asked for it' => [static function (): void {
            DB::transaction(static fn () => app(PeoplePersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail('luis@example.test')));
        }];
    }

    /**
     * @param  Closure(self): void  $remove
     */
    #[DataProvider('removals')]
    public function test_taking_something_away_never_brings_it_forward(Closure $remove): void
    {
        $this->archiveOn('2027-03-03 12:00');
        $this->travelToDisplay('2028-09-10 12:00');
        $this->shop->people()->create(['name' => 'Luis Gómez', 'email' => 'luis@example.test']);
        $this->shop->interactions()->create(['occurred_on' => '2028-09-10', 'kind' => 'call', 'body' => 'Siguen cerrados']);

        $this->travelToDisplay('2030-09-01 12:00');
        $remove($this);
        $this->assertSame('2030-09-11', app(ArchivedPeopleRetention::class)->endsOn($this->shop->refresh())?->format('Y-m-d'));

        $this->travelToDisplay('2030-09-10 23:59');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertModelExists($this->marta);

        $this->travelToDisplay('2030-09-11 00:01');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertModelMissing($this->marta);
    }

    /** Never beyond the day it is changed, nor back */
    public function test_a_note_moved_to_another_day_counts_from_that_day(): void
    {
        $this->archiveOn('2027-03-03 12:00');
        $note = $this->shop->interactions()->firstOrFail();
        $endsOn = fn (): ?string => app(ArchivedPeopleRetention::class)->endsOn($this->shop->refresh())?->format('Y-m-d');

        $this->travelToDisplay('2028-05-10 12:00');
        $note->update(['occurred_on' => '2028-05-01']);
        $this->assertSame('2030-05-02', $endsOn());

        $note->update(['occurred_on' => '2206-01-01']);
        $this->assertSame('2030-05-11', $endsOn());

        $note->update(['occurred_on' => '2020-01-01']);
        $this->assertSame('2030-05-11', $endsOn());
    }

    public function test_changing_somebody_s_card_does_not_start_it_again(): void
    {
        $this->archiveOn('2027-03-03 12:00');
        $this->travelToDisplay('2029-03-01 12:00');
        $this->marta->update(['role' => 'Encargada']);

        $this->travelToDisplay('2029-03-04 03:30');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 0);
    }

    public function test_an_organization_in_use_again_stops_it_and_archiving_it_again_starts_over(): void
    {
        $archive = app(OrganizationArchiveServiceInterface::class);
        $this->archiveOn('2027-03-03 12:00');
        $this->travelToDisplay('2028-12-01 12:00');
        $archive->unarchive($this->shop);
        $this->assertNull($this->shop->refresh()->last_movement_at);

        $this->travelToDisplay('2035-01-01 03:30');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 1);

        $archive->archive($this->shop);
        $this->travelToDisplay('2037-01-01 03:30');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 1);

        $this->travelToDisplay('2037-01-02 03:30');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 0);
    }

    /** Archived by a version that did not write it down: counted since the first night that sees it */
    public function test_an_organization_archived_nobody_knows_when_counts_from_the_first_night(): void
    {
        DB::table('contacts_organizations')->where('id', $this->shop->id)->update(['status' => 'archived']);
        $updatedAt = $this->shop->refresh()->updated_at;
        $this->assertNull($this->shop->last_movement_at);

        $this->travelToDisplay('2030-05-05 03:30');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 1);
        $this->assertTrue($this->shop->refresh()->last_movement_at?->equalTo(now()));
        $this->assertEquals($updatedAt, $this->shop->updated_at);

        $this->travelToDisplay('2032-05-05 03:30');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 1);

        $this->travelToDisplay('2032-05-06 03:30');
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 0);
    }

    public function test_the_period_is_the_one_in_force_that_night(): void
    {
        $this->archiveOn('2027-03-03 12:00');
        $this->travelToDisplay('2030-03-04 03:30');
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::ArchivedContacts, 6));
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 1);

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::ArchivedContacts, 3));
        $this->eraseArchived()->assertSuccessful()->run();
        $this->assertDatabaseCount('contacts_people', 0);
    }

    public function test_nothing_is_erased_when_the_period_cannot_be_read(): void
    {
        $this->archiveOn('2027-03-03 12:00');
        $this->travelToDisplay('2040-01-01 03:30');
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());

        $this->eraseArchived()->assertFailed()->run();

        $this->assertDatabaseCount('contacts_people', 1);
    }

    /** Read again holding the rows: whoever has just lengthened it is heard */
    public function test_a_period_that_stops_being_readable_half_way_stops_the_run(): void
    {
        $this->shop->people()->create(['name' => 'Luis Gómez']);
        $this->archiveOn('2027-03-03 12:00');
        $this->travelToDisplay('2040-01-01 03:30');
        $reads = 0;
        $this->policyAnswering(function () use (&$reads): RetentionPeriod {
            return ++$reads > 2 ? throw RetentionPolicyUnavailableException::unreadable() : new RetentionPeriod(2, RetentionUnit::Years);
        });

        $this->eraseArchived()->assertFailed()->run();

        $this->assertDatabaseCount('contacts_people', 2);
        // Before anything, for the organization and holding its cards
        $this->assertSame(3, $reads);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->archiveOn('2027-03-03 12:00');
        $this->travelToDisplay('2029-03-04 03:30');
        $this->eraseArchived()->assertSuccessful()->run();
        $stored = $this->stored();

        $this->travelToDisplay('2029-03-05 03:30');
        $this->eraseArchived()->assertSuccessful()->run();

        $this->assertSame($stored, $this->stored());
    }

    public function test_the_card_of_the_same_person_in_an_organization_in_use_stays(): void
    {
        $other = OrganizationModel::query()->create(['name' => 'Otra tienda', 'type' => 'shop', 'notes' => 'Está Marta García']);
        $card = $other->people()->create(['name' => 'Marta García', 'email' => 'marta@example.test']);
        $this->archiveOn('2027-03-03 12:00');
        $this->travelToDisplay('2029-03-04 03:30');

        $this->eraseArchived()->assertSuccessful()->run();

        $this->assertSame([$card->id], PersonModel::query()->pluck('id')->all());
        $this->assertSame('Está Marta García', $other->refresh()->notes);
        $this->assertSame('marta@example.test', $card->refresh()->email);
    }

    /** All its people stay for another night, and those of the others go (contacts#57) */
    public function test_an_organization_that_fails_loses_nobody_and_does_not_stop_the_others(): void
    {
        $luis = $this->shop->people()->create(['name' => 'Luis Gómez']);
        $others = [$this->anotherShop('Antes'), $this->anotherShop('Después')];
        $this->archiveOn('2027-03-03 12:00');
        foreach ($others as $other) {
            app(OrganizationArchiveServiceInterface::class)->archive($other);
        }
        $this->travelToDisplay('2029-03-04 03:30');
        $this->failingWithMarta();

        $this->eraseArchived()->expectsOutputToContain('People of archived organizations erased: 2.')->assertFailed()->run();

        $this->assertEqualsCanonicalizing([$this->marta->id, $luis->id], PersonModel::query()->pluck('id')->all());
        $this->assertSame('Marta está de baja', InteractionModel::query()->firstOrFail()->body);
        $this->assertSame('Preguntar a Marta García', $this->shop->refresh()->notes);
    }

    /** One that fails every night delays all its people: whoever runs the site sees it, and never whose it is (contacts#57) */
    public function test_an_organization_that_fails_is_in_the_page_of_errors_without_anybody_s_data(): void
    {
        $this->useOwnSystemErrorsDatabase();
        $this->archiveOn('2027-03-03 12:00');
        $this->failingWithMarta();
        $logged = [];
        Log::listen(static function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message;
        });

        foreach (['2029-03-04 03:30', '2029-03-05 03:30'] as $night) {
            $this->travelToDisplay($night);
            $this->eraseArchived()->assertFailed()->run();
        }

        $errors = $this->recordedSystemErrors();
        $this->assertCount(1, $errors);
        $this->assertSame(ArchivedPeopleNotErasedException::class, $errors[0]['exception_class']);
        $this->assertSame('contacts', $errors[0]['module']);
        $this->assertSame(2, (int) $errors[0]['occurrences']);

        $told = array_values(array_filter($logged, static fn (MessageLogged $message): bool => $message->level === 'error'));
        $this->assertCount(2, $told);
        $this->assertSame($this->shop->id, $told[0]->context['organization_id']);
        $this->assertSame(RuntimeException::class, $told[0]->context['cause']);

        $everything = json_encode($errors, JSON_THROW_ON_ERROR).implode("\n", array_map(
            static fn (MessageLogged $message): string => $message->message.print_r(array_map(static fn (mixed $value): string => $value instanceof Throwable ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR), $message->context), true),
            $logged,
        ));
        foreach (['Marta', 'García', 'marta@example.test', '612345678', '612 345 678', $this->marta->id] as $hers) {
            $this->assertStringNotContainsString($hers, $everything);
        }
    }

    private function failingWithMarta(): void
    {
        PersonModel::deleting(function (PersonModel $person): void {
            if ($person->id === $this->marta->id) {
                throw new RuntimeException("Marta García marta@example.test 612345678 {$person->id}");
            }
        });
    }

    private function anotherShop(string $name): OrganizationModel
    {
        $shop = OrganizationModel::query()->create(['name' => $name, 'type' => 'shop']);
        $shop->people()->create(['name' => "Persona de {$name}"]);

        return $shop;
    }

    private function eraseArchived(): PendingCommand
    {
        $command = $this->artisan('contacts:erase-archived-people');
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function archiveOn(string $wallTime): void
    {
        $this->travelToDisplay($wallTime);
        app(OrganizationArchiveServiceInterface::class)->archive($this->shop);
    }

    private function travelToDisplay(string $wallTime): void
    {
        $this->travelTo(CarbonImmutable::parse($wallTime, 'Europe/Madrid'));
    }

    /**
     * @param  Closure(): RetentionPeriod  $answer
     */
    private function policyAnswering(Closure $answer): void
    {
        $policy = Mockery::mock(RetentionPolicyInterface::class);
        $policy->allows('period')->andReturnUsing($answer);
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        $rows = [];

        foreach (['organizations', 'people', 'interactions', 'agreements', 'links'] as $table) {
            $rows[$table] = DB::table("contacts_{$table}")->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }
}
