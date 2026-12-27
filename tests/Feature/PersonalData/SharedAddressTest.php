<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\PersonalData;

use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Impersonation\ImpersonationContext;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Contacts\Domain\Enums\AgreementKind;
use Modules\Contacts\Domain\Enums\InteractionKind;
use Modules\Contacts\Domain\Enums\OrganizationType;
use Modules\Contacts\Filament\RelationManagers\PeopleRelationManager;
use Modules\Contacts\Filament\Resources\OrganizationResource;
use Modules\Contacts\Filament\Resources\OrganizationResource\Pages\CreateOrganization;
use Modules\Contacts\Filament\Resources\OrganizationResource\Pages\EditOrganization;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\PersonalData\PeoplePersonalDataSource;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An address several people answer never hands over nor erases anybody, not even once a single card is
 * left with it, and what the panel does instead (contacts#29).
 */
final class SharedAddressTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    private const string EMAIL = 'tienda@example.test';

    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    private OrganizationModel $shop;

    private PersonModel $marta;

    private PersonModel $luis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([OrganizationResource::class]);
        $this->actingAsPanelAdmin();
        $this->shop = OrganizationModel::query()->create(['name' => 'Tienda', 'type' => OrganizationType::Shop, 'email' => self::EMAIL, 'notes' => 'Marta García y Luis Soto atienden en tienda@example.test']);
        $this->marta = $this->shop->people()->create(['name' => 'Marta García', 'email' => self::EMAIL, 'phone' => '612345678']);
        $this->luis = $this->shop->people()->create(['name' => 'Luis Soto', 'email' => 'Tienda@example.test', 'notes' => 'Compañero de Marta García']);
    }

    /**
     * @return Testable<Component>
     */
    private function people(): Testable
    {
        return Livewire::test(PeopleRelationManager::class, ['ownerRecord' => $this->shop, 'pageClass' => EditOrganization::class]);
    }

    private function assertNobodyIsHandedOverNorErased(): void
    {
        $source = app(PeoplePersonalDataSource::class);
        $subject = PersonalDataSubject::forEmail(self::EMAIL);
        $before = DB::table('contacts_people')->orderBy('id')->get()->all();

        $this->assertStringNotContainsString('Luis', json_encode($source->exportFor($subject), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->assertSame(PersonalDataErasureOutcome::RetainedByLaw, DB::transaction(static fn () => $source->eraseFor($subject))->outcome);
        $this->assertEquals($before, DB::table('contacts_people')->orderBy('id')->get()->all());
    }

    public function test_the_one_left_when_the_other_is_deleted_is_never_taken_for_who_asks(): void
    {
        $this->assertNobodyIsHandedOverNorErased();

        $this->people()
            ->callAction(TestAction::make('delete')->table($this->marta), data: ['confirmation' => true])
            ->assertHasNoActionErrors();

        $this->assertModelMissing($this->marta);
        $this->assertTrue($this->luis->refresh()->email_is_shared);
        $this->assertNobodyIsHandedOverNorErased();
    }

    public function test_the_one_left_when_the_other_changes_their_address_too(): void
    {
        $this->people()
            ->callAction(TestAction::make('edit')->table($this->marta), data: ['email' => 'marta@example.test'])
            ->assertHasNoActionErrors();

        $this->assertFalse($this->marta->refresh()->email_is_shared);
        $this->assertTrue($this->luis->refresh()->email_is_shared);
        $this->assertNobodyIsHandedOverNorErased();
    }

    public function test_the_one_left_when_the_organization_of_the_other_is_deleted_too(): void
    {
        $other = OrganizationModel::query()->create(['name' => 'Otra', 'type' => OrganizationType::Shop]);
        $elsewhere = $other->people()->create(['name' => 'Ana Pérez', 'email' => self::EMAIL]);

        $this->shop->delete();

        $this->assertTrue($elsewhere->refresh()->email_is_shared);
    }

    public function test_one_person_with_two_cards_is_not_marked(): void
    {
        $this->luis->delete();
        PersonModel::query()->update(['email_is_shared' => false]);
        $again = $this->shop->people()->create(['name' => 'marta garcia', 'email' => self::EMAIL]);

        $this->marta->refresh()->delete();

        $this->assertFalse($again->refresh()->email_is_shared);
    }

    public function test_another_address_keeps_the_mark_until_somebody_takes_it_off(): void
    {
        $this->luis->forceFill(['email_is_shared' => true])->save();

        $this->people()
            ->callAction(TestAction::make('edit')->table($this->luis), data: ['email' => 'general@example.test'])
            ->assertHasNoActionErrors();

        $this->assertSame(['general@example.test', true], [$this->luis->refresh()->email, $this->luis->email_is_shared]);

        $this->people()
            ->callAction(TestAction::make('edit')->table($this->luis), data: ['email' => 'luis@example.test', 'email_is_shared' => false])
            ->assertHasNoActionErrors();

        $this->assertFalse($this->luis->refresh()->email_is_shared);
    }

    public function test_the_same_address_written_otherwise_stays_shared(): void
    {
        $this->luis->forceFill(['email_is_shared' => true])->save();

        $this->people()
            ->callAction(TestAction::make('edit')->table($this->luis), data: ['email' => 'TIENDA@example.test', 'role' => 'Encargado'])
            ->assertHasNoActionErrors();

        $this->assertTrue($this->luis->refresh()->email_is_shared);
    }

    public function test_a_single_card_can_be_marked_by_hand(): void
    {
        $this->marta->delete();
        PersonModel::query()->update(['email_is_shared' => false]);

        $this->people()
            ->callAction(TestAction::make('edit')->table($this->luis->refresh()), data: ['email_is_shared' => true])
            ->assertHasNoActionErrors();

        $this->assertTrue($this->luis->refresh()->email_is_shared);
        $this->assertNobodyIsHandedOverNorErased();
    }

    public function test_a_person_created_with_the_organization_can_be_marked(): void
    {
        Livewire::test(CreateOrganization::class)
            ->fillForm(['name' => 'Ateneo', 'type' => OrganizationType::Other->value, 'people' => [['name' => 'Ana Pérez', 'email' => 'ateneo@example.test', 'email_is_shared' => true]]])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(PersonModel::query()->where('email', 'ateneo@example.test')->sole()->email_is_shared);
    }

    public function test_deleting_a_person_leaves_the_texts_as_they_were_unless_asked(): void
    {
        $entry = $this->entryWithMarta();

        $this->people()->callAction(TestAction::make('delete')->table($this->marta), data: ['confirmation' => true]);

        $this->assertSame(['Marta dice que sí', null], [$entry->refresh()->body, $entry->person_id]);
        $this->assertStringContainsString('Marta García', (string) $this->shop->refresh()->notes);
    }

    public function test_deleting_a_person_with_their_data_takes_them_out_of_every_text(): void
    {
        $entry = $this->entryWithMarta();
        $agreement = $this->shop->agreements()->create(['title' => 'Taller de Marta García', 'kind' => AgreementKind::Other]);

        $this->people()
            ->callAction(TestAction::make('delete')->table($this->marta), data: ['everywhere' => true, 'confirmation' => true])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertModelMissing($this->marta);
        $this->assertSame(['', null], [$entry->refresh()->body, $entry->person_id]);
        $this->assertSame('Taller de [dato retirado]', $agreement->refresh()->title);
        $this->assertSame('Compañero de [dato retirado]', $this->luis->refresh()->notes);
        // The address is of Luis too, and of the shop
        $this->shop->refresh();
        $this->assertSame([self::EMAIL, '[dato retirado] y Luis Soto atienden en tienda@example.test'], [$this->shop->email, $this->shop->notes]);
        $this->assertTrue($this->luis->email_is_shared);
        $this->assertNobodyIsHandedOverNorErased();
    }

    /** What the note for whoever answers says to do when every card is of who asks */
    public function test_nothing_is_left_of_somebody_with_two_names_once_erased_by_hand_and_looked_for_again(): void
    {
        $this->luis->delete();
        $this->marta->forceFill(['email_is_shared' => false])->save();
        $other = $this->shop->people()->create(['name' => 'Marta López', 'email' => self::EMAIL]);
        $elsewhere = OrganizationModel::query()->create(['name' => 'Otra', 'type' => OrganizationType::Shop, 'notes' => 'Marta López y Marta García, tienda@example.test']);

        foreach ([$this->marta, $other] as $card) {
            $this->people()->callAction(TestAction::make('delete')->table($card), data: ['everywhere' => true, 'confirmation' => true])->assertHasNoActionErrors();
        }

        // The second one was marked when the first one went, so the address looked like somebody else's
        $this->assertSame('[dato retirado] y [dato retirado], tienda@example.test', $elsewhere->refresh()->notes);
        $erasure = DB::transaction(static fn () => app(PeoplePersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail(self::EMAIL)));

        $this->assertFalse($erasure->needsReview);
        $this->assertSame('[dato retirado] y [dato retirado], [dato retirado]', $elsewhere->refresh()->notes);
        $this->assertNull($this->shop->refresh()->email);
    }

    public function test_a_card_without_an_address_can_be_erased_from_the_panel(): void
    {
        $ana = $this->shop->people()->create(['name' => 'Ana Pérez']);
        $entry = $this->shop->interactions()->create(['occurred_on' => '2026-11-10', 'kind' => InteractionKind::Call, 'body' => 'Ana dice que no', 'person_id' => $ana->id]);

        $this->people()->callAction(TestAction::make('delete')->table($ana), data: ['everywhere' => true, 'confirmation' => true]);

        $this->assertModelMissing($ana);
        $this->assertSame('', $entry->refresh()->body);
        $this->assertFalse($this->luis->refresh()->email_is_shared);
    }

    public function test_the_general_address_stays_when_the_card_says_it_is_shared(): void
    {
        $this->shop->update(['phone' => '910000000']);
        $this->marta->delete();

        $this->people()->callAction(TestAction::make('delete')->table($this->luis->refresh()), data: ['everywhere' => true, 'confirmation' => true]);

        $this->assertModelMissing($this->luis);
        $this->assertSame([self::EMAIL, '910000000'], [$this->shop->refresh()->email, $this->shop->phone]);
        $this->assertStringNotContainsString('Luis Soto', (string) $this->shop->notes);
    }

    public function test_the_texts_name_them_until_their_last_card_is_erased(): void
    {
        $other = OrganizationModel::query()->create(['name' => 'Otra', 'type' => OrganizationType::Shop]);
        $again = $other->people()->create(['name' => 'Marta García', 'email' => 'marta@example.test']);

        $this->people()->callAction(TestAction::make('delete')->table($this->marta), data: ['everywhere' => true, 'confirmation' => true]);
        $this->assertStringContainsString('Marta García', (string) $this->shop->refresh()->notes);

        Livewire::test(PeopleRelationManager::class, ['ownerRecord' => $other, 'pageClass' => EditOrganization::class])
            ->callAction(TestAction::make('delete')->table($again), data: ['everywhere' => true, 'confirmation' => true]);
        $this->assertStringNotContainsString('Marta García', (string) $this->shop->refresh()->notes);
    }

    public function test_it_is_not_deleted_without_the_box(): void
    {
        $this->people()
            ->callAction(TestAction::make('delete')->table($this->marta), data: ['everywhere' => true, 'confirmation' => false])
            ->assertHasActionErrors(['confirmation']);

        $this->assertModelExists($this->marta);
    }

    public function test_neither_dialog_changes_anything_while_impersonating_in_read_only_mode(): void
    {
        $target = $this->actingAsPanelAdmin();
        app(ImpersonationContext::class)->activate(UserModel::factory()->admin()->create(), $target, ImpersonationMode::ReadOnly, 'log-id');

        $this->people()->callAction(TestAction::make('delete')->table($this->marta), data: ['everywhere' => true, 'confirmation' => true]);
        $this->people()->callAction(TestAction::make('edit')->table($this->luis), data: ['email_is_shared' => true]);

        $this->assertModelExists($this->marta);
        $this->assertFalse($this->luis->refresh()->email_is_shared);
        $this->assertStringContainsString('Marta García', (string) $this->shop->refresh()->notes);
    }

    private function entryWithMarta(): InteractionModel
    {
        return $this->shop->interactions()->create(['occurred_on' => '2026-11-10', 'kind' => InteractionKind::Call, 'body' => 'Marta dice que sí', 'person_id' => $this->marta->id]);
    }
}
