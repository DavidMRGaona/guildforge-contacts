<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasedDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Application\PersonalData\Services\PersonalDataRequestsInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\Requests\PersonalDataErasureProgress;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Contacts\Domain\Enums\AgreementKind;
use Modules\Contacts\Domain\Enums\InteractionKind;
use Modules\Contacts\Domain\Enums\OrganizationType;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\PersonalData\PeoplePersonalDataSource;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class PeoplePersonalDataSourceTest extends PersonalDataSourceTestCase
{
    private const string EMAIL = 'marta@example.test';

    protected ?string $moduleName = 'contacts';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(PeoplePersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $shop = $this->organization(['email' => $person->email, 'phone' => $person->phone, 'notes' => 'Pregunta por '.$person->name()]);
        $contact = $this->person($shop, [
            'name' => $person->name(),
            'role' => 'Encargo de '.$person->firstName,
            'email' => $person->email,
            'phone' => $person->phone,
            'notes' => $person->firstName.' prefiere el correo',
        ]);
        $this->entry($shop, ['person_id' => $contact->id, 'body' => 'Con '.$person->firstName.', '.$person->phone]);
        $this->entry($shop, ['body' => 'Llamar a '.$person->name().' ('.trim($person->email).')']);
        $shop->agreements()->create([
            'title' => 'Descuento de '.$person->name(),
            'kind' => AgreementKind::Discount,
            'conditions' => 'Lo confirma '.$person->name().' en el '.$person->phone,
        ]);
        $this->person($shop, ['name' => 'Otra persona', 'role' => 'Sustituye a '.$person->name(), 'notes' => 'Compañera de '.$person->name()]);
    }

    protected function personalDataTables(): array
    {
        return ['contacts_people', 'contacts_interactions', 'contacts_organizations', 'contacts_agreements'];
    }

    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function organization(array $attributes = []): OrganizationModel
    {
        return OrganizationModel::query()->create($attributes + ['name' => 'Tienda', 'type' => OrganizationType::Shop]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function person(OrganizationModel $organization, array $attributes = []): PersonModel
    {
        return $organization->people()->create($attributes + ['name' => 'Marta García']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function entry(OrganizationModel $organization, array $attributes = []): InteractionModel
    {
        return $organization->interactions()->create($attributes + [
            'occurred_on' => '2026-11-10',
            'kind' => InteractionKind::Meeting,
            'body' => 'Hablamos del descuento.',
        ]);
    }

    private function erase(?PersonalDataSubject $subject = null): PersonalDataErasureDTO
    {
        return DB::transaction(fn (): PersonalDataErasureDTO => $this->personalDataSource()->eraseFor($subject ?? PersonalDataSubject::forEmail(self::EMAIL)));
    }

    private function exported(?PersonalDataSubject $subject = null): string
    {
        $export = $this->personalDataSource()->exportFor($subject ?? PersonalDataSubject::forEmail(self::EMAIL));

        return json_encode([$export->data, $export->records], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function test_every_column_is_known(): void
    {
        // A new column must be looked at: does it hold anything about somebody?
        $known = [
            'contacts_organizations' => ['id', 'name', 'type', 'status', 'website', 'email', 'phone', 'address', 'notes', 'last_movement_at', 'details_settled', 'created_at', 'updated_at'],
            'contacts_people' => ['id', 'organization_id', 'name', 'role', 'email', 'email_is_shared', 'phone', 'notes', 'created_at', 'updated_at'],
            'contacts_interactions' => ['id', 'organization_id', 'occurred_on', 'kind', 'body', 'person_id', 'author_id', 'created_at', 'updated_at', 'agreement_id'],
            'contacts_agreements' => ['id', 'organization_id', 'title', 'kind', 'status', 'starts_on', 'ends_on', 'review_on', 'conditions', 'document_url', 'responsible_id', 'last_reminded_for', 'created_at', 'updated_at'],
            'contacts_links' => ['id', 'organization_id', 'agreement_id', 'record_type', 'record_id', 'created_by', 'created_at', 'updated_at'],
        ];

        $tables = array_values(array_filter(
            Schema::getTableListing(schemaQualified: false),
            static fn (string $table): bool => str_starts_with($table, 'contacts_'),
        ));
        $this->assertEqualsCanonicalizing(array_keys($known), $tables);

        foreach ($known as $table => $columns) {
            $this->assertEqualsCanonicalizing($columns, Schema::getColumnListing($table), $table);
        }
    }

    public function test_erasing_deletes_the_person_and_empties_their_entries(): void
    {
        $shop = $this->organization(['email' => 'info@example.test', 'phone' => '910000000']);
        $contact = $this->person($shop, ['email' => self::EMAIL]);
        $theirs = $this->entry($shop, ['person_id' => $contact->id, 'body' => 'Marta está de baja.']);
        $other = $this->entry($shop, ['body' => 'Marta llamará.']);

        $erasure = $this->erase();

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $erasure->outcome);
        $this->assertModelMissing($contact);
        $theirs->refresh();
        $this->assertSame('', $theirs->body);
        $this->assertNull($theirs->person_id);
        $this->assertSame('2026-11-10', $theirs->occurred_on->format('Y-m-d'));
        $this->assertSame(InteractionKind::Meeting, $theirs->kind);
        // A name alone may be anybody's
        $this->assertSame('Marta llamará.', $other->refresh()->body);
        $shop->refresh();
        $this->assertSame(['info@example.test', '910000000'], [$shop->email, $shop->phone]);
    }

    public function test_only_what_names_the_person_leaves_the_other_texts(): void
    {
        $shop = $this->organization(['notes' => "Abre a las 10.\nMARTA GARCIA lleva los pedidos (Marta@Example.test, 612 34 56 78)."]);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => '+34 612345678']);
        $elsewhere = $this->organization(['name' => 'Asociación', 'notes' => 'Recomendada por Marta  García, no por Marta Garcíaz.']);

        $this->erase();

        $this->assertSame("Abre a las 10.\n[dato retirado] lleva los pedidos ([dato retirado], [dato retirado]).", $shop->refresh()->notes);
        $this->assertSame('Recomendada por [dato retirado], no por Marta Garcíaz.', $elsewhere->refresh()->notes);
    }

    public function test_an_address_with_no_card_is_found_in_the_texts(): void
    {
        $shop = $this->organization(['notes' => 'Escribir a marta@example.test. No a otramarta@example.test ni a marta@example.testing.']);

        $this->assertStringContainsString('1 texto interno', $this->exported());
        $this->assertStringNotContainsString('Escribir a', $this->exported());
        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $this->erase()->outcome);
        $this->assertSame('Escribir a [dato retirado]. No a otramarta@example.test ni a marta@example.testing.', $shop->refresh()->notes);
        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forEmail(self::EMAIL))->isEmpty());
    }

    public function test_the_same_person_in_two_organizations_is_one_person(): void
    {
        $this->person($this->organization(), ['email' => self::EMAIL]);
        $this->person($this->organization(['name' => 'Asociación']), ['name' => 'marta  garcia', 'email' => 'MARTA@example.test ']);

        $exported = $this->exported();
        $this->assertStringContainsString('Tienda', $exported);
        $this->assertStringContainsString('Asociación', $exported);

        $this->erase();
        $this->assertSame(0, PersonModel::query()->count());
    }

    public function test_an_address_several_people_share_is_nobodys(): void
    {
        $shop = $this->organization(['email' => 'tienda@example.test', 'notes' => 'tienda@example.test']);
        $first = $this->person($shop, ['email' => 'tienda@example.test', 'notes' => 'Lleva los pedidos']);
        $this->person($shop, ['name' => 'Pedro Ruiz', 'email' => 'Tienda@example.test']);
        $entry = $this->entry($shop, ['person_id' => $first->id]);
        $before = $this->everything();
        $subject = PersonalDataSubject::forEmail('tienda@example.test');

        $logged = [];
        Log::listen(function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.json_encode($message->context);
        });

        $exported = $this->exported($subject);
        foreach (['Marta', 'Pedro', 'pedidos', 'descuento', 'más de una', 'otra persona'] as $private) {
            $this->assertStringNotContainsString($private, $exported);
        }
        $this->assertStringContainsString('Escribe a la asociación', $exported);

        $erasure = $this->erase($subject);
        $this->assertSame([PersonalDataErasureOutcome::RetainedByLaw, true, false], [$erasure->outcome, $erasure->needsReview, $erasure->restErased]);
        $this->assertStringContainsString('No podemos confirmar', (string) $erasure->retentionReason);
        $this->assertStringNotContainsString('más de una', (string) $erasure->retentionReason);
        $this->assertSame($before, $this->everything());
        $this->assertSame('Hablamos del descuento.', $entry->refresh()->body);

        // For whoever keeps the contacts to look into, without saying whose address it is
        $warnings = implode("\n", array_filter($logged, static fn (string $line): bool => str_contains($line, 'Contacts:')));
        $this->assertNotSame('', $warnings);
        $this->assertStringNotContainsString('example.test', $warnings);
    }

    public function test_whoever_answers_the_request_is_told_what_was_found_and_where_to_sort_it_out(): void
    {
        $person = PersonalDataPerson::make();
        $shop = $this->organization();
        $this->person($shop, ['name' => $person->name(), 'email' => $person->email, 'phone' => $person->phone]);
        $this->person($shop, ['name' => 'Pedro Ruiz', 'email' => $person->email]);

        $note = $this->assertNobodyKnowsWhose($person);

        $this->assertStringStartsWith('Hay 2 fichas de contacto con este correo. Tienen nombres distintos, o alguna tiene marcada', $note);
        $this->assertStringContainsString('en Contactos, sin el filtro Estado', $note);
        $this->assertStringNotContainsString('Pedro', $note);
    }

    public function test_one_card_marked_as_shared_is_told_as_one(): void
    {
        $person = PersonalDataPerson::make();
        $this->person($this->organization(), ['name' => $person->name(), 'email' => $person->email, 'email_is_shared' => true]);

        $this->assertStringStartsWith('Hay una ficha de contacto con este correo, y tiene marcada la casilla', $this->assertNobodyKnowsWhose($person));
    }

    #[DataProvider('languages')]
    public function test_the_note_fits_and_names_the_box_and_the_filter_as_the_panel_does(string $locale): void
    {
        $this->app->setLocale($locale);

        foreach ([1, 2, 9999] as $cards) {
            $note = trans_choice('contacts::personal_data.people.shared.staff', $cards, ['count' => $cards]);

            $this->assertLessThanOrEqual(PersonalDataErasureDTO::MAX_REASON_LENGTH, mb_strlen($note));
            foreach (['contacts::contacts.fields.email_is_shared', 'contacts::contacts.filters.status', 'contacts::contacts.navigation.contacts', 'filament.data_requests.title'] as $label) {
                $this->assertStringContainsString(__($label), $note);
            }
            // With the names made alike, the one no card has any more would stay in the other texts
            $this->assertDoesNotMatchRegularExpression('/mismo nombre|same name/i', $note);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function languages(): iterable
    {
        yield 'Spanish' => ['es'];
        yield 'English' => ['en'];
    }

    /** Neither the copy nor the erasure touches or hands over anything. Answers the note, the same in both */
    private function assertNobodyKnowsWhose(PersonalDataPerson $person): string
    {
        $subject = PersonalDataSubject::forEmail($person->email);
        $erasure = $this->assertPersonalDataReviewIsTrue($subject, $person);
        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertFalse($erasure->restErased);
        $this->assertTrue($export->needsReview);
        $this->assertPersonalDataNoteStaysApart($export);
        $this->assertSame(['notice'], array_keys($export->data));
        $this->assertSame($erasure->forStaff, $export->forStaff);

        return (string) $erasure->forStaff;
    }

    /**
     * @return array<string, array<int, array<mixed>>>
     */
    private function everything(): array
    {
        $rows = [];
        foreach ($this->personalDataTables() as $table) {
            $rows[$table] = array_map(static fn (object $row): array => (array) $row, DB::table($table)->orderBy('id')->get()->all());
        }

        return $rows;
    }

    public function test_the_contact_details_of_who_works_alone_are_theirs(): void
    {
        $alone = $this->organization(['name' => 'Ilustración', 'email' => 'Marta@example.test', 'phone' => '600 11 22 33', 'address' => 'Calle Mayor, 1']);
        $busy = $this->organization(['name' => 'Librería', 'email' => self::EMAIL, 'phone' => '910000000']);
        $this->person($busy, ['name' => 'Pedro Ruiz']);

        $exported = $this->exported();
        $this->assertStringContainsString('600 11 22 33', $exported);
        $this->assertStringNotContainsString('910000000', $exported);
        $this->assertStringNotContainsString('Pedro', $exported);

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $this->erase()->outcome);

        $alone->refresh();
        $this->assertSame(['Ilustración', null, null, 'Calle Mayor, 1'], [$alone->name, $alone->email, $alone->phone, $alone->address]);
        // Somebody else answers there, and nothing says the telephone is of whoever has the address
        $busy->refresh();
        $this->assertSame([null, '910000000'], [$busy->email, $busy->phone]);
    }

    public function test_the_telephone_of_the_organization_goes_when_it_is_the_persons(): void
    {
        $shop = $this->organization(['email' => 'info@example.test', 'phone' => '0034 612-345-678']);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => '612345678']);

        $this->erase();

        $shop->refresh();
        $this->assertSame(['info@example.test', null], [$shop->email, $shop->phone]);
    }

    #[DataProvider('severalTelephones')]
    public function test_every_telephone_of_a_card_is_looked_for(string $phones): void
    {
        $shop = $this->organization(['phone' => '612345678', 'notes' => 'Al 612 34 56 78, al 0034 600111222 o al 699999999']);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => $phones]);

        $this->erase();

        $shop->refresh();
        $this->assertNull($shop->phone);
        $this->assertSame('Al [dato retirado], al [dato retirado] o al 699999999', $shop->notes);
    }

    /** @return iterable<string, array{string}> */
    public static function severalTelephones(): iterable
    {
        yield 'a slash' => ['612345678 / 600111222'];
        yield 'a space' => ['612345678 600111222'];
        yield 'a dash' => ['612345678 - 600111222'];
        yield 'prefixes' => ['+34 612 345 678 +34 600 111 222'];
        yield 'old prefixes' => ['0034 612345678 0034 600111222'];
        yield 'in pairs' => ['612 34 56 78 600 11 12 22'];
        yield 'nothing' => ['612345678600111222'];
        yield 'a prefix in the first' => ['+34612345678 600111222'];
        yield 'an old prefix in the first' => ['0034612345678 600111222'];
        yield 'old prefixes with no space' => ['0034612345678 0034600111222'];
        yield 'a prefix and nothing' => ['0034612345678600111222'];
    }

    public function test_a_name_or_telephone_somebody_else_has_too_stays(): void
    {
        $shop = $this->organization(['phone' => '910000000', 'notes' => 'Marta García, 910000000']);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => '910000000']);
        $namesake = $this->person($shop, ['email' => 'otra@example.test', 'phone' => '910 000 000']);

        $this->erase();

        $this->assertModelExists($namesake);
        $shop->refresh();
        $this->assertSame(['910000000', 'Marta García, 910000000'], [$shop->phone, $shop->notes]);
    }

    public function test_the_copy_says_everything_about_the_person_and_nothing_about_the_others(): void
    {
        $shop = $this->organization(['notes' => 'Nota interna de la tienda']);
        $contact = $this->person($shop, ['role' => 'Encargada', 'email' => self::EMAIL, 'phone' => '612345678', 'notes' => 'Prefiere el correo. Avisa a Pedro Ruiz']);
        $this->person($shop, ['name' => 'Pedro Ruiz', 'email' => 'pedro@example.test', 'phone' => '699 111 222']);
        $author = UserModel::factory()->create(['name' => 'Quien Escribe', 'display_name' => 'Quien Escribe']);
        $this->entry($shop, ['person_id' => $contact->id, 'author_id' => $author->id, 'body' => 'Marta y Pedro Ruiz (pedro@example.test, 699111222) aceptan.']);
        $this->entry($shop, ['body' => 'Una entrada sin persona']);

        $exported = $this->exported();

        foreach (['Marta García', 'Encargada', self::EMAIL, '612345678', 'Prefiere el correo', 'Tienda', '10/11/2026', '2026-11-10', 'Reunión', 'aceptan'] as $theirs) {
            $this->assertStringContainsString($theirs, $exported);
        }
        foreach (['Pedro', 'pedro@', '699', 'Quien Escribe', 'Nota interna de la tienda', 'sin persona', $contact->id, $shop->id] as $private) {
            $this->assertStringNotContainsString($private, $exported);
        }
    }

    public function test_an_account_without_a_verified_address_finds_nothing(): void
    {
        $contact = $this->person($this->organization(), ['email' => self::EMAIL]);
        $subject = PersonalDataSubject::forAccount((string) UserModel::factory()->create()->id);

        $this->assertTrue($this->personalDataSource()->exportFor($subject)->isEmpty());
        $this->assertSame(PersonalDataErasureOutcome::Erased, $this->erase($subject)->outcome);
        $this->assertModelExists($contact);
    }

    public function test_only_the_texts_of_an_agreement_that_named_the_person_change(): void
    {
        $shop = $this->organization();
        $this->person($shop, ['email' => self::EMAIL]);
        $named = $shop->agreements()->create(['title' => 'Taller de Marta García', 'kind' => AgreementKind::Other]);
        $other = $shop->agreements()->create(['title' => 'Descuento', 'kind' => AgreementKind::Discount, 'conditions' => 'Lo lleva Marta García']);

        $this->erase();

        $this->assertSame('Taller de [dato retirado]', $named->refresh()->title);
        $this->assertSame(['Descuento', 'Lo lleva [dato retirado]'], [$other->refresh()->title, $other->conditions]);
    }

    #[DataProvider('namesInsideOthers')]
    public function test_a_name_inside_the_longer_one_of_somebody_else_stays(string $name, string $longer): void
    {
        $shop = $this->organization(['notes' => "Viene {$longer} con {$name}. Llamar a {$longer}."]);
        $this->person($shop, ['name' => $name, 'email' => self::EMAIL]);
        $this->person($shop, ['name' => $longer, 'email' => 'otra@example.test']);

        $this->erase();

        $this->assertSame("Viene {$longer} con [dato retirado]. Llamar a {$longer}.", $shop->refresh()->notes);
    }

    /** @return iterable<string, array{string, string}> */
    public static function namesInsideOthers(): iterable
    {
        yield 'at the start' => ['Marta Ruiz', 'Marta Ruiz Gómez'];
        yield 'a compound name' => ['José Luis', 'José Luis Soto'];
        yield 'at the end' => ['Ana Pérez', 'María Ana Pérez'];
    }

    public function test_the_copy_hides_the_others_but_not_the_person_whose_name_holds_theirs(): void
    {
        $shop = $this->organization();
        $contact = $this->person($shop, ['name' => 'Marta Ruiz Gómez', 'email' => self::EMAIL]);
        $this->person($shop, ['name' => 'Marta Ruiz', 'email' => 'otra@example.test']);
        $this->entry($shop, ['person_id' => $contact->id, 'body' => 'Marta Ruiz Gómez viene con Marta Ruiz.']);

        $this->assertStringContainsString('Marta Ruiz Gómez viene con [otra persona].', $this->exported());
    }

    #[DataProvider('namesOfAnyAlphabet')]
    public function test_a_name_is_found_whatever_its_letters(string $name, string $written): void
    {
        $shop = $this->organization(['notes' => "Preguntar por {$written}."]);
        $this->person($shop, ['name' => $name, 'email' => self::EMAIL]);

        $this->erase();

        $this->assertSame('Preguntar por [dato retirado].', $shop->refresh()->notes);
    }

    /** @return iterable<string, array{string, string}> */
    public static function namesOfAnyAlphabet(): iterable
    {
        yield 'Vietnamese' => ['Nguyễn Thị Hà', 'Nguyễn Thị Hà'];
        yield 'Vietnamese without marks' => ['Nguyễn Thị Hà', 'Nguyen Thi Ha'];
        yield 'Cyrillic' => ['Сергей Иванов', 'Сергей ИВАНОВ'];
        yield 'marks apart' => ['Сергей Иванов', "Серге\u{0438}\u{0306} Иванов"];
        yield 'another apostrophe' => ["Sinéad O'Brien", 'Sinéad O’Brien'];
        yield 'the other way round' => ['Sinéad O’Brien', "Sinead O'Brien"];
    }

    #[DataProvider('telephonesAsWritten')]
    public function test_a_telephone_is_found_as_the_card_has_it(string $phone, string $written): void
    {
        $shop = $this->organization(['notes' => "Llamar al {$written}."]);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => $phone]);

        $this->erase();

        $this->assertSame('Llamar al [dato retirado].', $shop->refresh()->notes);
    }

    /** @return iterable<string, array{string, string}> */
    public static function telephonesAsWritten(): iterable
    {
        yield 'North American' => ['+1 (212) 555-0123', '+1 (212) 555-0123'];
        yield 'North American, spaced otherwise' => ['+1 (212) 555-0123', '0012125550123'];
        yield 'British' => ['+44 20 7946 0958', '+44 20 7946 0958'];
        yield 'German, long' => ['+49 1512 34567890', '+49 1512 34567890'];
        yield 'with an extension' => ['910000000 ext. 12', '910000000 ext. 12'];
        yield 'with an extension, spaced otherwise' => ['910 000 000, extensión 12', '910000000 ext 12'];
    }

    public function test_the_telephone_of_a_switchboard_is_not_of_whoever_has_an_extension(): void
    {
        $shop = $this->organization(['phone' => '910 000 000', 'notes' => 'Centralita: 910000000. Marta: 910000000 ext. 12']);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => '910000000 ext. 12']);

        $this->erase();

        $shop->refresh();
        $this->assertSame(['910 000 000', 'Centralita: 910000000. Marta: [dato retirado]'], [$shop->phone, $shop->notes]);
    }

    #[DataProvider('telephonesOfAnOrganization')]
    public function test_only_their_number_leaves_the_telephones_of_the_organization(string $phones, ?string $left): void
    {
        $shop = $this->organization(['phone' => $phones]);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => '612345678']);
        $this->person($shop, ['name' => 'Pedro Ruiz']);

        $this->erase();

        $this->assertSame($left, $shop->refresh()->phone);
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function telephonesOfAnOrganization(): iterable
    {
        yield 'only theirs' => ['+34 612 345 678', null];
        yield 'first of two' => ['612345678 / 910000000', '910000000'];
        yield 'last of two' => ['910 000 000, 612345678', '910 000 000'];
        yield 'with nothing between' => ['910000000 612345678', '910000000'];
        yield 'in groups, with nothing between' => ['910 000 000 612 345 678', '910 000 000'];
        yield 'with whose it is' => ['910000000 / 612345678 (Marta)', '910000000'];
        yield 'none of them' => ['910000000 / 920000000', '910000000 / 920000000'];
    }

    public function test_the_copy_has_only_their_number_of_those_of_the_organization(): void
    {
        $shop = $this->organization(['phone' => '910000000 / 612 345 678 / 699111222']);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => '612345678']);

        $exported = $this->exported();

        $this->assertStringContainsString('612 345 678', $exported);
        $this->assertStringNotContainsString('910000000', $exported);
        $this->assertStringNotContainsString('699111222', $exported);
    }

    public function test_the_copy_of_who_works_alone_has_no_number_of_somebody_else(): void
    {
        $this->organization(['email' => self::EMAIL, 'phone' => '910000000 / 699 111 222']);
        $this->person($this->organization(['name' => 'Otra']), ['name' => 'Pedro Ruiz', 'phone' => '699111222']);

        $exported = $this->exported();

        $this->assertStringContainsString('910000000', $exported);
        $this->assertStringNotContainsString('699 111 222', $exported);
    }

    /** The card says the country and the organization does not (contacts#55) */
    public function test_a_short_foreign_telephone_goes_when_it_is_written_without_its_country(): void
    {
        $shop = $this->organization(['phone' => '910 000 000 / 812 345']);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => '+376 812 345']);

        $this->assertStringContainsString('"phone":"812 345"', $this->exported());
        $erasure = $this->erase();

        $this->assertSame('910 000 000', $shop->refresh()->phone);
        $this->assertFalse($erasure->needsReview);
    }

    #[DataProvider('switchboards')]
    public function test_a_switchboard_with_the_digits_of_a_short_foreign_telephone_stays_and_somebody_is_told(string $phone): void
    {
        $shop = $this->organization(['phone' => $phone]);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => '+376 812 345']);

        $erasure = $this->erase();

        $this->assertSame($phone, $shop->refresh()->phone);
        $this->assertTrue($erasure->needsReview);
    }

    /** @return iterable<string, array{string}> */
    public static function switchboards(): iterable
    {
        yield 'as the end of another' => ['910 812 345'];
        yield 'as an extension' => ['910 000 000 ext. 812345'];
    }

    public function test_telephones_that_can_be_read_otherwise_stay_and_somebody_is_told(): void
    {
        $shop = $this->organization(['phone' => '910 612 345 678']);
        $contact = $this->person($shop, ['email' => self::EMAIL, 'phone' => '612345678']);
        $logged = [];
        Log::listen(function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.json_encode($message->context);
        });

        $exported = $this->exported();
        $erasure = $this->erase();

        $this->assertStringNotContainsString('910 612', $exported);
        $this->assertModelMissing($contact);
        $this->assertSame('910 612 345 678', $shop->refresh()->phone);
        $this->assertTrue($erasure->needsReview);
        $this->assertStringContainsString('Los teléfonos de una organización', (string) $erasure->retentionReason);
        // Erased again with the telephones as they are, nothing would tell of them: the order is said
        $this->assertStringContainsString('Antes de repetir el borrado', (string) $erasure->retentionReason);
        $this->assertStringContainsString('en la lista de Contactos', (string) $erasure->retentionReason);
        $warnings = implode("\n", array_filter($logged, static fn (string $line): bool => str_contains($line, 'Contacts:')));
        $this->assertStringContainsString($shop->id, $warnings);
        $this->assertStringNotContainsString('345', str_replace($shop->id, '', $warnings));
    }

    public function test_all_but_the_telephones_that_can_be_read_otherwise_is_erased(): void
    {
        $person = PersonalDataPerson::make();
        $subject = PersonalDataSubject::forEmail($person->email);
        $this->seedPersonalData($subject, $person);
        $this->organization(['name' => 'Otra', 'phone' => '910 '.implode(' ', str_split($person->phoneDigits(), 3))]);

        $erasure = $this->assertPersonalDataReviewIsTrue($subject, $person, ['contacts_organizations' => ['phone']]);

        $this->assertTrue($erasure->restErased);
        // The core says it, wherever it tells what was done
        $this->assertStringNotContainsString('Todo lo demás', (string) $erasure->retentionReason);
    }

    /** What the administration does: erase, correct the telephones by hand and erase again */
    public function test_the_request_is_answered_once_the_telephones_are_corrected_by_hand(): void
    {
        $shop = $this->organization(['phone' => '910 612 345 678']);
        $this->person($shop, ['email' => self::EMAIL, 'phone' => '612345678']);
        $admin = (string) UserModel::factory()->admin()->create()->id;
        $requests = $this->app->make(PersonalDataRequestsInterface::class);
        $erase = static function () use ($requests, $admin): PersonalDataErasedDTO {
            $target = $requests->targetOfAddress($admin, self::EMAIL);

            return $requests->erase($admin, $target, $requests->previewErasure($admin, $target)->acceptance());
        };

        $first = $erase();
        $this->assertSame(['contacts.people'], array_map(static fn (PersonalDataSourceErasureDTO $kept): string => $kept->key, $first->kept));
        $this->assertSame(PersonalDataErasureProgress::Partial, $first->progress());

        $shop->refresh()->update(['phone' => '910']);
        $second = $erase();
        // What is left is that the first one was done, which the core writes down
        $this->assertNotContains('contacts.people', array_map(static fn (PersonalDataSourceErasureDTO $kept): string => $kept->key, $second->kept));
        $this->assertSame(PersonalDataErasureProgress::Complete, $second->progress());
    }

    public function test_a_preview_that_is_rolled_back_tells_nobody_of_the_telephones(): void
    {
        $this->person($this->organization(['phone' => '910 612 345 678']), ['email' => self::EMAIL, 'phone' => '612345678']);
        $logged = [];
        Log::listen(function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message;
        });

        DB::beginTransaction();
        $this->assertTrue($this->erase()->needsReview);
        DB::rollBack();

        $this->assertSame([], array_filter($logged, static fn (string $line): bool => str_contains($line, 'Contacts:')));
    }

    public function test_telephones_that_may_be_of_somebody_else_are_not_handed_over_to_who_works_alone(): void
    {
        $this->organization(['email' => self::EMAIL, 'phone' => '910000000 / 910 699 111 222']);
        $this->person($this->organization(['name' => 'Otra']), ['name' => 'Pedro Ruiz', 'phone' => '699111222']);

        $exported = $this->exported();

        $this->assertStringContainsString('910000000', $exported);
        $this->assertStringNotContainsString('699 111 222', $exported);
    }

    public function test_who_works_alone_loses_the_telephone_of_the_organization_too(): void
    {
        $shop = $this->organization(['email' => self::EMAIL, 'phone' => '910000000']);
        $this->person($shop, ['email' => self::EMAIL]);

        $this->assertStringContainsString('910000000', $this->exported());
        $this->erase();

        $shop->refresh();
        $this->assertSame([null, null], [$shop->email, $shop->phone]);
    }

    public function test_a_card_named_with_a_number_stops_nobody(): void
    {
        $shop = $this->organization(['notes' => 'Marta García, o el 612345678']);
        $this->person($shop, ['email' => self::EMAIL, 'notes' => 'Se turna con 612345678']);
        $number = $this->person($shop, ['name' => '612345678', 'email' => 'numero@example.test', 'notes' => 'Avisa a Marta García']);

        $this->assertStringContainsString('Marta García', $this->exported());
        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $this->erase()->outcome);
        $this->assertSame('Avisa a [dato retirado]', $number->refresh()->notes);
        $this->assertSame('[dato retirado], o el 612345678', $shop->refresh()->notes);

        $theirs = PersonalDataSubject::forEmail('numero@example.test');
        $this->assertStringContainsString('612345678', $this->exported($theirs));
        $this->assertSame(PersonalDataErasureOutcome::Erased, $this->erase($theirs)->outcome);
        $this->assertModelMissing($number);
    }

    public function test_a_title_that_grows_still_fits(): void
    {
        $shop = $this->organization();
        $this->person($shop, ['name' => 'Al Bo', 'email' => self::EMAIL]);
        $agreement = $shop->agreements()->create(['title' => str_repeat('x', 249).' Al Bo', 'kind' => AgreementKind::Other]);

        $this->erase();

        $this->assertLessThanOrEqual(255, mb_strlen($agreement->refresh()->title));
        $this->assertStringNotContainsString('Al Bo', $agreement->title);
    }
}
