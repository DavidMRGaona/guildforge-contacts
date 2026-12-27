<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\PersonalData;

use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use ArrayObject;
use Carbon\CarbonImmutable;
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
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * A telephone of another country that is short without it may be anything else in a note: «20.12.2026» is a day and
 * a Danish mobile. It stays, and somebody is told where to look (contacts#59).
 */
final class ShortTelephonesInTextsTest extends ModuleTestCase
{
    private const string EMAIL = 'marta@example.test';

    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    private OrganizationModel $shop;

    private OrganizationModel $other;

    private PersonModel $marta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-03-03 12:00', 'Europe/Madrid'));
        $this->shop = OrganizationModel::query()->create(['name' => 'Tienda', 'type' => 'shop']);
        $this->other = OrganizationModel::query()->create(['name' => 'Otra', 'type' => 'shop']);
        $this->marta = $this->shop->people()->create(['name' => 'Marta García', 'email' => self::EMAIL, 'phone' => '+376 812 345']);
    }

    public function test_a_note_with_it_stays_and_whoever_answers_is_told_where_to_look(): void
    {
        $this->other->update(['notes' => 'Llamar al 812 345 por la tarde. Lo dice Marta García']);
        $this->shop->interactions()->create(['occurred_on' => '2027-03-01', 'kind' => 'call', 'body' => 'Volver a llamar al 812345']);

        $answer = $this->erase();

        $this->assertTrue($answer->needsReview);
        $this->assertTrue($answer->restErased);
        $this->assertModelMissing($this->marta);
        $this->assertSame('Llamar al 812 345 por la tarde. Lo dice [dato retirado]', $this->other->refresh()->notes);
        $this->assertSame('2027-04-03', $answer->retainedUntil?->format('Y-m-d'));
        $this->assertStringContainsString('Otra (notas), Tienda (historial)', (string) $answer->forStaff);
        $this->assertStringContainsString('notas internas', (string) $answer->retentionReason);

        foreach ([$answer->forStaff, $answer->retentionReason] as $said) {
            foreach (['812', '345', 'Marta', 'por la tarde', self::EMAIL] as $never) {
                $this->assertStringNotContainsString($never, (string) $said);
            }
        }

        // Nor is the person told of any organization
        foreach (['Otra', 'Tienda'] as $organization) {
            $this->assertStringNotContainsString($organization, (string) $answer->retentionReason);
        }
    }

    public function test_it_is_looked_for_in_every_text_and_each_place_is_said_once(): void
    {
        $this->other->update(['notes' => 'Móvil 812345']);
        $this->other->people()->create(['name' => 'Luis Gómez', 'role' => 'Compañero, 812 345', 'notes' => 'Antes 812-345']);
        $this->other->agreements()->create(['title' => 'Preguntar en el 812 345', 'kind' => 'other', 'conditions' => 'Al 812.345']);
        foreach (['Dejó el 812 345', 'Otra vez el 812 345'] as $body) {
            $this->other->interactions()->create(['occurred_on' => '2027-03-01', 'kind' => 'call', 'body' => $body]);
        }

        $this->assertStringContainsString('Otra (notas, personas de contacto, acuerdos, historial)', (string) $this->erase()->forStaff);
    }

    /** @return iterable<string, array{string, string}> */
    public static function textsThatAreNot(): iterable
    {
        yield 'with its country: it goes' => ['+376 812 345', 'Llamar al +376 812 345'];
        yield 'as long as one of here: it goes' => ['612 345 678', 'Llamar al 612 345 678'];
        yield 'a longer number' => ['+376 812 345', 'Pedido 98123456'];
        yield 'another number' => ['+376 812 345', 'Llamar al 812 346'];
        yield 'nothing' => ['+376 812 345', 'Sin teléfonos'];
    }

    #[DataProvider('textsThatAreNot')]
    public function test_nothing_is_said_of_what_is_told_apart(string $phone, string $notes): void
    {
        $this->marta->update(['phone' => $phone]);
        $this->other->update(['notes' => $notes]);

        $answer = $this->erase();

        $this->assertFalse($answer->needsReview);
        $this->assertStringNotContainsString($phone, (string) $this->other->refresh()->notes);
    }

    /** The day of the report */
    public function test_a_day_that_is_also_a_danish_mobile_stays(): void
    {
        $this->marta->update(['phone' => '+45 20 12 20 26']);
        $this->other->update(['notes' => 'Se renueva el 20.12.2026']);

        $this->assertTrue($this->erase()->needsReview);
        $this->assertSame('Se renueva el 20.12.2026', $this->other->refresh()->notes);
    }

    public function test_one_that_somebody_else_has_too_is_nobody_s(): void
    {
        $this->other->update(['notes' => 'Llamar al 812 345']);
        $this->other->people()->create(['name' => 'Luis Gómez', 'phone' => '812 345']);

        $this->assertFalse($this->erase()->needsReview);
    }

    /** Both at once: the telephones of an organization and a note */
    public function test_the_telephones_and_the_notes_are_told_together(): void
    {
        $this->shop->update(['phone' => '91 812 345']);
        $this->other->update(['notes' => 'Llamar al 812 345']);

        $answer = $this->erase();

        $this->assertTrue($answer->needsReview);
        $this->assertStringContainsString('Los teléfonos de una organización y unas notas internas', (string) $answer->retentionReason);
        $this->assertStringContainsString('Otra (notas)', (string) $answer->forStaff);
    }

    /** However many there are and long their names, the answer fits: a longer one would fail the whole erasure */
    public function test_with_many_organizations_it_says_how_many_more(): void
    {
        foreach (range(1, 6) as $number) {
            $shop = OrganizationModel::query()->create(['name' => $number.str_repeat(' muy larga', 20), 'type' => 'shop', 'notes' => 'El 812 345']);
            $shop->people()->create(['name' => "Persona {$number}", 'notes' => 'El 812 345']);
            $shop->agreements()->create(['title' => 'El 812 345', 'kind' => 'other']);
            $shop->interactions()->create(['occurred_on' => '2027-03-01', 'kind' => 'call', 'body' => 'El 812 345']);
        }

        foreach (['es', 'en'] as $locale) {
            app()->setLocale($locale);
            DB::beginTransaction();
            $answer = $this->erase();
            DB::rollBack();

            $this->assertStringContainsString($locale === 'es' ? 'y 3 organizaciones más' : 'and 3 more organizations', (string) $answer->forStaff);
            $this->assertLessThanOrEqual(PersonalDataErasureDTO::MAX_REASON_LENGTH, mb_strlen((string) $answer->forStaff));
        }
    }

    /** What the panel shows before confirming */
    public function test_the_preview_says_the_same_and_changes_nothing(): void
    {
        $this->other->update(['notes' => 'Llamar al 812 345']);

        $preview = app(PersonalDataReaderInterface::class)->previewErasure(PersonalDataSubject::forEmail(self::EMAIL));

        $this->assertModelExists($this->marta);
        $said = array_values(array_filter($preview->erasures, static fn (PersonalDataSourceErasureDTO $source): bool => $source->key === 'contacts.people'));
        $this->assertCount(1, $said);
        $this->assertTrue($said[0]->erasure->needsReview);
        $this->assertEquals($this->erase(), $said[0]->erasure);
    }

    public function test_the_log_says_where_and_never_whose(): void
    {
        $this->other->update(['notes' => 'Llamar al 812 345']);
        $logged = $this->warnings();

        $this->erase();

        $this->assertSame([['texts' => [$this->other->id => ['notes']]]], $this->contextsOf($logged));
    }

    public function test_deleting_the_card_from_the_panel_says_where_to_look_too(): void
    {
        $this->other->update(['notes' => 'Llamar al 812 345']);

        $toLookAt = app(ContactsWriter::class)->deletePerson($this->marta, true);

        $this->assertSame(['Otra' => ['notes']], $toLookAt->texts);
        $this->assertSame([], $toLookAt->telephones);
    }

    /** What of the people who go with her is not looked at: it goes too */
    public function test_the_nightly_run_counts_them_too(): void
    {
        $this->app->make(Kernel::class)->registerCommand($this->app->make(EraseArchivedPeopleCommand::class));
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $luis = $this->shop->people()->create(['name' => 'Luis Gómez', 'notes' => 'Es el 812 345']);
        $this->shop->interactions()->create(['occurred_on' => '2027-03-01', 'kind' => 'call', 'body' => 'Al 812 345', 'person_id' => $luis->id]);
        $this->other->update(['notes' => 'Llamar al 812 345']);
        app(OrganizationArchiveServiceInterface::class)->archive($this->shop);
        $logged = $this->warnings();

        $this->travelTo(CarbonImmutable::parse('2029-03-05 03:30', 'Europe/Madrid'));
        $command = $this->artisan('contacts:erase-archived-people');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('Organizations whose telephones or notes somebody has to look at: 1.')->assertSuccessful()->run();

        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame([['texts' => [$this->other->id => ['notes']]]], $this->contextsOf($logged));
    }

    /**
     * @param  ArrayObject<int, MessageLogged>  $logged
     * @return list<array<array-key, mixed>>
     */
    private function contextsOf(ArrayObject $logged): array
    {
        return array_values(array_map(static fn (MessageLogged $message): array => $message->context, $logged->getArrayCopy()));
    }

    private function erase(): PersonalDataErasureDTO
    {
        return DB::transaction(static fn (): PersonalDataErasureDTO => app(PeoplePersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail(self::EMAIL)));
    }

    /** @return ArrayObject<int, MessageLogged> */
    private function warnings(): ArrayObject
    {
        $logged = new ArrayObject;
        Log::listen(static function (MessageLogged $message) use ($logged): void {
            if ($message->level === 'warning') {
                $logged->append($message);
            }
        });

        return $logged;
    }
}
