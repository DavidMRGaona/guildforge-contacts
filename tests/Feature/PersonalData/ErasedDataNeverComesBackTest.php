<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Contacts\Domain\Enums\AgreementKind;
use Modules\Contacts\Domain\Enums\InteractionKind;
use Modules\Contacts\Domain\Enums\OrganizationType;
use Modules\Contacts\Filament\RelationManagers\AgreementsRelationManager;
use Modules\Contacts\Filament\RelationManagers\InteractionsRelationManager;
use Modules\Contacts\Filament\RelationManagers\PeopleRelationManager;
use Modules\Contacts\Filament\Resources\AgreementResource;
use Modules\Contacts\Filament\Resources\AgreementResource\Pages\EditAgreement;
use Modules\Contacts\Filament\Resources\OrganizationResource;
use Modules\Contacts\Filament\Resources\OrganizationResource\Pages\EditOrganization;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\PersonalData\PeoplePersonalDataSource;
use Modules\Contacts\Infrastructure\Services\ContactsWriter;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\SiteNotifications\AssertsNamedPeople;

/**
 * Whatever was open while somebody was erased saves nothing of theirs (contacts#29).
 */
final class ErasedDataNeverComesBackTest extends ModuleTestCase
{
    use AssertsNamedPeople;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    private OrganizationModel $shop;

    private PersonModel $marta;

    private PersonModel $pedro;

    private InteractionModel $theirs;

    private AgreementModel $agreement;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([OrganizationResource::class, AgreementResource::class]);
        $this->actingAsPanelAdmin();
        $this->shop = OrganizationModel::query()->create(['name' => 'Tienda', 'type' => OrganizationType::Shop, 'phone' => '612345678', 'notes' => 'Marta García lleva los pedidos']);
        $this->marta = $this->shop->people()->create(['name' => 'Marta García', 'email' => 'marta@example.test', 'phone' => '612345678']);
        $this->pedro = $this->shop->people()->create(['name' => 'Pedro Ruiz', 'notes' => 'Sustituye a Marta García']);
        $this->theirs = $this->shop->interactions()->create(['occurred_on' => '2026-11-10', 'kind' => InteractionKind::Call, 'body' => 'Marta está de baja', 'person_id' => $this->marta->id]);
        $this->agreement = $this->shop->agreements()->create(['title' => 'Taller de Marta García', 'kind' => AgreementKind::Other]);
    }

    private function eraseMarta(): void
    {
        DB::transaction(fn () => app(PeoplePersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail('marta@example.test')));
    }

    /**
     * @return array<string, mixed>
     */
    private function tab(): array
    {
        return ['ownerRecord' => $this->shop, 'pageClass' => EditOrganization::class];
    }

    public function test_the_page_of_an_organization_open_meanwhile_is_not_saved(): void
    {
        $page = Livewire::test(EditOrganization::class, ['record' => $this->shop->id]);
        $this->eraseMarta();

        $page->fillForm(['website' => 'https://example.test'])->call('save')->assertNotified(__('contacts::contacts.changed.title'));

        $this->shop->refresh();
        $this->assertSame([null, null, '[dato retirado] lleva los pedidos'], [$this->shop->phone, $this->shop->website, $this->shop->notes]);
    }

    public function test_the_page_saves_twice_and_after_being_archived(): void
    {
        $page = Livewire::test(EditOrganization::class, ['record' => $this->shop->id]);
        $page->fillForm(['name' => 'Una'])->call('save')->assertHasNoFormErrors();
        OrganizationModel::query()->whereKey($this->shop->id)->update(['status' => 'archived']);
        $page->fillForm(['name' => 'Otra'])->call('save')->assertHasNoFormErrors();

        $this->assertSame('Otra', $this->shop->refresh()->name);

        OrganizationModel::query()->whereKey($this->shop->id)->update(['notes' => 'Cambiadas']);
        $page->fillForm(['name' => 'Y otra'])->call('save')->assertNotified(__('contacts::contacts.changed.title'));
        $this->assertSame('Cambiadas', $this->shop->refresh()->notes);
    }

    public function test_the_page_of_an_agreement_saves_twice(): void
    {
        $page = Livewire::test(EditAgreement::class, ['record' => $this->agreement->id]);
        $page->fillForm(['title' => 'Una', 'review_on' => '2027-02-01'])->call('save')->assertHasNoFormErrors();
        $page->fillForm(['title' => 'Otra'])->call('save')->assertHasNoFormErrors();

        $this->assertSame('Otra', $this->agreement->refresh()->title);
    }

    public function test_the_page_of_an_agreement_open_meanwhile_is_not_saved(): void
    {
        $page = Livewire::test(EditAgreement::class, ['record' => $this->agreement->id]);
        $this->eraseMarta();

        $page->fillForm(['conditions' => 'Los martes'])->call('save')->assertNotified(__('contacts::contacts.changed.title'));

        $this->agreement->refresh();
        $this->assertSame(['Taller de [dato retirado]', null], [$this->agreement->title, $this->agreement->conditions]);
    }

    public function test_the_dialog_of_an_agreement_open_meanwhile_is_not_saved(): void
    {
        $tab = Livewire::test(AgreementsRelationManager::class, $this->tab())->mountAction(TestAction::make('edit')->table($this->agreement));
        $this->eraseMarta();
        $tab->callMountedAction()->assertNotified(__('contacts::contacts.changed.title'));

        $this->assertSame('Taller de [dato retirado]', $this->agreement->refresh()->title);
    }

    public function test_the_dialog_of_somebody_else_open_meanwhile_is_not_saved(): void
    {
        $tab = Livewire::test(PeopleRelationManager::class, $this->tab())->mountAction(TestAction::make('edit')->table($this->pedro));
        $this->eraseMarta();
        $tab->callMountedAction()->assertNotified(__('contacts::contacts.changed.title'));

        $this->assertSame('Sustituye a [dato retirado]', $this->pedro->refresh()->notes);
    }

    public function test_an_emptied_entry_stays_empty(): void
    {
        $tab = Livewire::test(InteractionsRelationManager::class, $this->tab())->mountAction(TestAction::make('edit')->table($this->theirs));
        $this->eraseMarta();
        $tab->callMountedAction()->assertNotified(__('contacts::contacts.changed.title'));

        $this->assertSame('', $this->theirs->refresh()->body);

        Livewire::test(InteractionsRelationManager::class, $this->tab())
            ->assertSee(__('contacts::contacts.interaction.body_erased'))
            ->assertActionHidden(TestAction::make('edit')->table($this->theirs))
            ->assertActionVisible(TestAction::make('delete')->table($this->theirs));
    }

    public function test_the_dialog_of_the_person_open_meanwhile_says_they_are_gone(): void
    {
        $tab = Livewire::test(PeopleRelationManager::class, $this->tab())->mountAction(TestAction::make('edit')->table($this->marta));
        $this->eraseMarta();
        $tab->callMountedAction()->assertNotified(__('contacts::contacts.changed.title'));

        $this->assertModelMissing($this->marta);
    }

    public function test_an_entry_changed_by_somebody_else_is_not_written_over(): void
    {
        $tab = Livewire::test(InteractionsRelationManager::class, $this->tab())->mountAction(TestAction::make('edit')->table($this->theirs));
        InteractionModel::query()->whereKey($this->theirs->id)->update(['body' => 'Otra cosa']);
        $tab->setActionData(['body' => 'Lo de antes'])->callMountedAction()->assertNotified(__('contacts::contacts.changed.title'));

        $this->assertSame('Otra cosa', $this->theirs->refresh()->body);
    }

    public function test_dialogs_save_when_nothing_changed(): void
    {
        Livewire::test(InteractionsRelationManager::class, $this->tab())
            ->callAction(TestAction::make('edit')->table($this->theirs), ['body' => 'Ya ha vuelto'])
            ->assertHasNoFormErrors();
        Livewire::test(PeopleRelationManager::class, $this->tab())
            ->callAction(TestAction::make('edit')->table($this->marta), ['role' => 'Encargada'])
            ->assertHasNoFormErrors();
        Livewire::test(AgreementsRelationManager::class, $this->tab())
            ->callAction(TestAction::make('edit')->table($this->agreement), ['conditions' => 'Los martes'])
            ->assertHasNoFormErrors();

        $this->assertSame('Ya ha vuelto', $this->theirs->refresh()->body);
        $this->assertSame('Encargada', $this->marta->refresh()->role);
        $this->assertSame('Los martes', $this->agreement->refresh()->conditions);
    }

    public function test_an_anonymized_account_is_never_written_again(): void
    {
        $gone = UserModel::factory()->create(['anonymized_at' => now()]);
        $away = UserModel::factory()->create();
        $away->delete();
        $writer = app(ContactsWriter::class);

        $entry = new InteractionModel(['organization_id' => $this->shop->id, 'occurred_on' => '2026-11-10', 'kind' => InteractionKind::Call, 'body' => 'Texto', 'author_id' => $gone->id]);
        $writer->create($entry);
        $writer->update($this->agreement, ['responsible_id' => $gone->id], $this->agreement->fingerprint());

        $this->assertNull($entry->refresh()->author_id);
        $this->assertNull($this->agreement->refresh()->responsible_id);

        // A deactivated one may come back
        $writer->update($this->agreement, ['responsible_id' => $away->id], $this->agreement->fingerprint());
        $this->assertSame($away->id, $this->agreement->refresh()->responsible_id);
    }

    public function test_deleting_an_agreement_or_its_organization_forgets_its_notices(): void
    {
        $other = $this->shop->agreements()->create(['title' => 'Descuento', 'kind' => AgreementKind::Discount]);
        $first = PersonReference::of(AgreementModel::NOTICE_REFERENCE, $this->agreement->id);
        $second = PersonReference::of(AgreementModel::NOTICE_REFERENCE, $other->id);
        $this->keepNoticesNaming($first);
        $this->keepNoticesNaming($second);

        $this->agreement->delete();
        $this->assertNoNoticeNames($first);

        $this->shop->delete();
        $this->assertNoNoticeNames($second);
    }
}
