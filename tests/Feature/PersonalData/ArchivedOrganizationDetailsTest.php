<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\PersonalData;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\PendingCommand;
use Modules\Contacts\Application\Services\OrganizationArchiveServiceInterface;
use Modules\Contacts\Console\Commands\EraseArchivedPeopleCommand;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\PersonalData\PeoplePersonalDataSource;
use Modules\Contacts\Infrastructure\Services\ContactsWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * The address and the telephones of the organizations when the period of an archived one is over
 * (contacts#37): only that of the person goes, and only from the archived one. Nobody asked for it, so
 * an organization in use never loses how to reach it. Whoever asks for their erasure still gets it all.
 */
final class ArchivedOrganizationDetailsTest extends ModuleTestCase
{
    private const string GENERAL = 'tienda@example.test';

    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(Kernel::class)->registerCommand($this->app->make(EraseArchivedPeopleCommand::class));
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->travelTo(CarbonImmutable::parse('2027-03-03 12:00', 'Europe/Madrid'));
    }

    public function test_an_organization_in_use_keeps_its_address_and_telephones_with_nobody_in_it(): void
    {
        $old = $this->organization('Tienda vieja', '910000000 / 612345678');
        $this->marta($old);
        $new = $this->organization('Tienda', '910000000 / 612345678', notes: 'Antes la llevaba Marta García');
        $this->archive($old);

        $this->eraseAfter('2029-03-04');

        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame([self::GENERAL, '910000000 / 612345678'], $this->details($new));
        $this->assertSame([null, '910000000'], $this->details($old));
        // The other texts are as before
        $this->assertSame('Antes la llevaba [dato retirado]', $new->notes);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function peopleInUse(): iterable
    {
        yield 'the same person: it is hers, and leaves the archived one' => ['Marta García', null];
        yield 'somebody else: it is nobody\'s, and stays in both' => ['Luis Gómez', self::GENERAL];
    }

    #[DataProvider('peopleInUse')]
    public function test_an_organization_in_use_keeps_them_with_somebody_in_it(string $name, ?string $leftInTheOld): void
    {
        $old = $this->organization('Tienda vieja', '910000000');
        $this->marta($old);
        $new = $this->organization('Tienda', '910000000 / 612345678');
        $card = $new->people()->create(['name' => $name, 'email' => self::GENERAL]);
        $this->archive($old);

        $this->eraseAfter('2029-03-04');

        $this->assertSame([$card->id], PersonModel::query()->pluck('id')->all());
        $this->assertSame(self::GENERAL, $card->refresh()->email);
        $this->assertSame([self::GENERAL, '910000000 / 612345678'], $this->details($new));
        $this->assertSame([$leftInTheOld, '910000000'], $this->details($old));
    }

    public function test_each_archived_organization_loses_them_when_its_own_time_is_over(): void
    {
        $first = $this->organization('Primera', '612345678 / 910000000');
        $second = $this->organization('Segunda', '920000000, 612 34 56 78');
        $this->marta($first);
        $this->marta($second);
        $this->archive($first);
        $this->travelTo(CarbonImmutable::parse('2028-03-03 12:00', 'Europe/Madrid'));
        $this->archive($second);

        $this->eraseAfter('2029-03-04');
        $this->assertSame([null, '910000000'], $this->details($first));
        $this->assertSame([self::GENERAL, '920000000, 612 34 56 78'], $this->details($second));
        $this->assertSame(1, $second->people()->count());

        $this->eraseAfter('2030-03-04');
        $this->assertSame([null, '910000000'], $this->details($first));
        $this->assertSame([null, '920000000'], $this->details($second));
        $this->assertDatabaseCount('contacts_people', 0);
    }

    /** What two of its people have is of the organization, whoever goes first */
    public function test_a_telephone_several_of_its_people_answer_stays(): void
    {
        $shop = $this->organization('Tienda', '910000000 / 612345678 / 699111222');
        $this->withTheSwitchboard($shop, 'Marta García', '612345678');
        $this->withTheSwitchboard($shop, 'Luis Gómez', '699111222');
        $this->archive($shop);

        $this->eraseAfter('2029-03-04');

        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame([self::GENERAL, '910000000'], $this->details($shop));
    }

    /** All of them or nobody: with one left behind, nobody could tell the switchboard from their own (contacts#57) */
    #[DataProvider('whoeverFails')]
    public function test_when_one_cannot_go_nothing_changes_and_all_go_the_next_night(string $fails): void
    {
        $shop = $this->organization('Tienda', '910000000 / 612345678 / 699111222', notes: 'Preguntar a Marta García o a Luis Gómez');
        $this->withTheSwitchboard($shop, 'Marta García', '612345678');
        $this->withTheSwitchboard($shop, 'Luis Gómez', '699111222');
        $this->archive($shop);
        $this->failsTheFirstNight($fails);
        $stored = $this->stored();

        $this->eraseAfter('2029-03-04', succeeds: false);
        $this->assertSame($stored, $this->stored());

        $this->eraseAfter('2029-03-05');
        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame([self::GENERAL, '910000000'], $this->details($shop));
        $this->assertSame('Preguntar a [dato retirado] o a [dato retirado]', $shop->notes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function whoeverFails(): iterable
    {
        yield 'the last one' => ['Luis Gómez'];
        yield 'the first one' => ['Marta García'];
    }

    /** What the panel writes between the two nights is looked at too (contacts#57) */
    #[DataProvider('addedMeanwhile')]
    public function test_what_is_added_after_a_night_that_failed_goes_too(string $column, string $added, ?string $left): void
    {
        $shop = $this->organization('Tienda', '910000000 / 612345678');
        $shop->update(['email' => 'info@tienda.example']);
        $this->withTheSwitchboard($shop, 'Marta García', '612345678');
        $shop->people()->create(['name' => 'Luis Gómez', 'email' => 'luis@tienda.example', 'phone' => '910000000 / 699111222']);
        $this->archive($shop);
        $this->failsTheFirstNight('Luis Gómez');
        $this->eraseAfter('2029-03-04', succeeds: false);

        app(ContactsWriter::class)->update($shop->refresh(), [$column => $added], $shop->fingerprint());
        $this->eraseAfter('2029-03-05');

        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame($left, $shop->refresh()->getAttribute($column));
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function addedMeanwhile(): iterable
    {
        yield 'their telephone' => ['phone', '910000000 / 699111222', '910000000'];
        yield 'their address' => ['email', 'luis@tienda.example', null];
        yield 'nothing of theirs' => ['phone', '910000000 / 920000000', '910000000 / 920000000'];
    }

    /** By a version that erased them one by one: the switchboard looks like it is only of whoever is left */
    public function test_an_organization_left_half_way_by_an_earlier_version_keeps_what_was_told_apart(): void
    {
        $shop = $this->organization('Tienda', '910000000');
        $this->withTheSwitchboard($shop, 'Luis Gómez', '699111222');
        $this->archive($shop);
        DB::table('contacts_organizations')->where('id', $shop->id)->update(['details_settled' => true]);

        $this->eraseAfter('2029-03-04');

        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame([self::GENERAL, '910000000'], $this->details($shop));
    }

    /** Written apart it would not fit in its column, and would fail every night */
    public function test_telephones_that_grow_when_one_is_taken_out_still_fit(): void
    {
        $shop = $this->organization('Tienda', '1/2/3/4/5/6/7/8/9/0/1/2/3/4/5/612345678');
        $this->marta($shop);
        $this->archive($shop);

        $this->eraseAfter('2029-03-04');

        $this->assertSame([null, '1/2/3/4/5/6/7/8/9/0/1/2/3/4/5'], $this->details($shop));
    }

    public function test_in_use_again_and_archived_later_its_details_are_looked_at_again(): void
    {
        $shop = $this->organization('Tienda', '910000000');
        $this->marta($shop);
        $this->archive($shop);
        $this->eraseAfter('2029-03-04');

        app(OrganizationArchiveServiceInterface::class)->unarchive($shop->refresh());
        $shop->update(['email' => self::GENERAL, 'phone' => '910000000 / 612345678']);
        $this->marta($shop);
        $this->archive($shop);
        $this->eraseAfter('2031-03-05');

        $this->assertSame([null, '910000000'], $this->details($shop));
    }

    public function test_somebody_added_after_the_others_went_leaves_no_telephone_behind(): void
    {
        $shop = $this->organization('Tienda', '910000000');
        $this->marta($shop);
        $this->archive($shop);
        $this->eraseAfter('2029-03-04');
        $shop->refresh()->update(['phone' => '910000000 / 699111222']);
        $shop->people()->create(['name' => 'Luis Gómez', 'phone' => '699111222']);

        $this->eraseAfter('2031-03-05');

        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame([null, '910000000'], $this->details($shop));
    }

    /** Two people with the same name and different addresses are two people */
    public function test_a_telephone_a_namesake_answers_too_stays(): void
    {
        $shop = $this->organization('Tienda', '612345678');
        $other = $this->organization('Otra', null);
        $this->marta($shop);
        $other->people()->create(['name' => 'Marta García', 'email' => 'otra@example.test', 'phone' => '612 345 678']);
        $this->archive($shop);

        $this->eraseAfter('2029-03-04');

        $this->assertSame([null, '612345678'], $this->details($shop));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function telephones(): iterable
    {
        yield 'hers among others' => ['910 000 000/+34 612-345-678/699111222', '910 000 000 / 699111222'];
        yield 'hers first, with commas' => ['0034 612345678, 910000000', '910000000'];
        yield 'with nothing between' => ['910 000 000 612 345 678', '910 000 000'];
        yield 'none is hers' => ['910000000 / 699 111 222', '910000000 / 699 111 222'];
        yield 'only hers' => ['612 34 56 78', null];
    }

    #[DataProvider('telephones')]
    public function test_only_hers_leaves_the_telephones_of_the_archived_one_with_nobody_left(string $phones, ?string $left): void
    {
        $shop = $this->organization('Tienda', $phones);
        $this->marta($shop);
        $this->archive($shop);

        $this->eraseAfter('2029-03-04');

        $this->assertSame([null, $left], $this->details($shop));
    }

    /** Nobody asked for it, so only the run says it */
    public function test_telephones_that_may_be_read_otherwise_stay_and_the_run_says_how_many_to_look_at(): void
    {
        $doubtful = [$this->organization('Tienda', '910 612 345 678'), $this->organization('Otra', '910000000612345678')];
        $clear = $this->organization('Clara', '910 000 000 612 345 678');

        foreach ([...$doubtful, $clear] as $organization) {
            $this->marta($organization);
            $this->archive($organization);
        }

        $logged = [];
        Log::listen(static function (MessageLogged $message) use (&$logged): void {
            if ($message->level === 'warning' && is_array($message->context['organizations'] ?? null)) {
                $logged = [...$logged, ...$message->context['organizations']];
            }
        });

        $this->eraseAfter('2029-03-04', says: 'Organizations whose telephones or notes somebody has to look at: 2.');

        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame(['910 612 345 678', '910000000612345678', '910 000 000'], [$doubtful[0]->refresh()->phone, $doubtful[1]->refresh()->phone, $clear->refresh()->phone]);
        $this->assertEqualsCanonicalizing([$doubtful[0]->id, $doubtful[1]->id], $logged);
    }

    /** One after another, the first would find the second's in the way and stay */
    #[DataProvider('orders')]
    public function test_what_goes_does_not_depend_on_who_goes_first(string $first, string $second): void
    {
        $shop = $this->organization('Tienda', '+34 612 345 678 699 111 222 12/910000000');

        foreach ([$first, $second] as $index => $phone) {
            $person = $shop->people()->make(['name' => "Persona Número {$index}", 'phone' => $phone]);
            // The cards go in the order of their ids
            $person->setAttribute('id', "00000000-0000-7000-8000-00000000000{$index}");
            $person->save();
        }

        $this->archive($shop);
        $this->eraseAfter('2029-03-04');

        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame('910000000', $shop->refresh()->phone);
    }

    /** @return iterable<string, array{string, string}> */
    public static function orders(): iterable
    {
        yield 'one way' => ['612345678', '699111222'];
        yield 'the other' => ['699111222', '612345678'];
    }

    /**
     * @return iterable<string, array{Closure(PersonModel): void}>
     */
    public static function erasuresOnRequest(): iterable
    {
        yield 'she asks for it' => [static function (): void {
            DB::transaction(static fn () => app(PeoplePersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail(self::GENERAL)));
        }];
        yield 'from the panel' => [static function (PersonModel $card): void {
            app(ContactsWriter::class)->deletePerson($card, true);
        }];
    }

    /**
     * @param  Closure(PersonModel): void  $erase
     */
    #[DataProvider('erasuresOnRequest')]
    public function test_an_erasure_on_request_still_takes_them_out_of_every_organization(Closure $erase): void
    {
        $old = $this->organization('Tienda vieja', '910000000 / 612345678');
        $card = $this->marta($old);
        $new = $this->organization('Tienda', '910000000 / 612345678');
        $this->archive($old);

        $erase($card);

        $this->assertSame([null, null], $this->details($old));
        $this->assertSame([null, null], $this->details($new));
    }

    private function organization(string $name, ?string $phone, ?string $notes = null): OrganizationModel
    {
        return OrganizationModel::query()->create(['name' => $name, 'type' => 'shop', 'email' => self::GENERAL, 'phone' => $phone, 'notes' => $notes]);
    }

    private function marta(OrganizationModel $organization): PersonModel
    {
        return $organization->people()->create(['name' => 'Marta García', 'email' => self::GENERAL, 'phone' => '612345678']);
    }

    private function withTheSwitchboard(OrganizationModel $organization, string $name, string $own): PersonModel
    {
        return $organization->people()->create(['name' => $name, 'email' => self::GENERAL, 'phone' => "910000000 / {$own}"]);
    }

    private function failsTheFirstNight(string $name): void
    {
        PersonModel::deleting(static function (PersonModel $person) use ($name): void {
            if ($person->name === $name && now()->isBefore('2029-03-05')) {
                throw new RuntimeException('Cut');
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        $rows = [];

        foreach (['contacts_organizations', 'contacts_people'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    private function archive(OrganizationModel $organization): void
    {
        app(OrganizationArchiveServiceInterface::class)->archive($organization);
    }

    private function eraseAfter(string $day, bool $succeeds = true, ?string $says = null): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 03:30", 'Europe/Madrid'));
        $command = $this->artisan('contacts:erase-archived-people');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $says === null ? $command->doesntExpectOutputToContain('has to look at') : $command->expectsOutputToContain($says);
        $command->assertExitCode($succeeds ? 0 : 1)->run();
    }

    /**
     * @return array{string|null, string|null}
     */
    private function details(OrganizationModel $organization): array
    {
        $organization->refresh();

        return [$organization->email, $organization->phone];
    }
}
