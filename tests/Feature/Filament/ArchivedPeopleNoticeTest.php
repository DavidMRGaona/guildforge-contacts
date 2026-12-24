<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\Filament;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Contacts\Application\Services\OrganizationArchiveServiceInterface;
use Modules\Contacts\Filament\RelationManagers\InteractionsRelationManager;
use Modules\Contacts\Filament\RelationManagers\PeopleRelationManager;
use Modules\Contacts\Filament\Resources\OrganizationResource;
use Modules\Contacts\Filament\Resources\OrganizationResource\Pages\EditOrganization;
use Modules\Contacts\Filament\Resources\OrganizationResource\Pages\ListOrganizations;
use Modules\Contacts\Filament\Resources\OrganizationResource\Pages\ViewOrganization;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * The panel says that archiving an organization ends up erasing its people, and since when (contacts#37).
 */
final class ArchivedPeopleNoticeTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    private OrganizationModel $shop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([OrganizationResource::class]);
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::ArchivedContacts, 3));
        $this->travelTo(CarbonImmutable::parse('2027-03-03 12:00', 'Europe/Madrid'));
        $this->actingAsPanelAdmin();
        $this->shop = OrganizationModel::query()->create(['name' => 'Tienda', 'type' => 'shop']);
        $this->shop->people()->create(['name' => 'Marta García']);
    }

    public function test_the_dialog_says_when_they_will_be_erased(): void
    {
        Livewire::test(EditOrganization::class, ['record' => $this->shop->getRouteKey()])
            ->mountAction('archive')
            ->assertMountedActionModalSee('se borrarán a partir del 04/03/2030');

        Livewire::test(ListOrganizations::class)
            ->mountAction(TestAction::make('archive')->table($this->shop))
            ->assertMountedActionModalSee('se borrarán a partir del 04/03/2030');
    }

    public function test_the_dialog_gives_no_day_when_the_period_cannot_be_read(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::failing());

        Livewire::test(EditOrganization::class, ['record' => $this->shop->getRouteKey()])
            ->mountAction('archive')
            ->assertMountedActionModalSee('cuando pase el plazo elegido en "Privacidad"')
            ->callMountedAction();

        $this->assertNotNull($this->shop->refresh()->last_movement_at);
    }

    public function test_the_page_of_an_archived_one_keeps_saying_it(): void
    {
        app(OrganizationArchiveServiceInterface::class)->archive($this->shop);
        $this->travelTo(CarbonImmutable::parse('2028-01-01 12:00', 'Europe/Madrid'));

        foreach ([EditOrganization::class, ViewOrganization::class] as $page) {
            Livewire::test($page, ['record' => $this->shop->getRouteKey()])
                ->assertSee('Los datos de sus personas de contacto se borrarán a partir del 04/03/2030.');
        }
    }

    public function test_the_page_says_the_new_day_once_somebody_or_a_note_is_added(): void
    {
        app(OrganizationArchiveServiceInterface::class)->archive($this->shop);
        $this->travelTo(CarbonImmutable::parse('2028-01-01 12:00', 'Europe/Madrid'));
        $page = Livewire::test(EditOrganization::class, ['record' => $this->shop->getRouteKey()])->assertSee('a partir del 04/03/2030');
        $tab = ['ownerRecord' => $this->shop, 'pageClass' => EditOrganization::class];

        Livewire::test(PeopleRelationManager::class, $tab)
            ->callAction(TestAction::make('create')->table(), ['name' => 'Luis Gómez'])
            ->assertHasNoActionErrors()
            ->assertDispatched('contacts-archived-people-changed');
        $page->dispatch('contacts-archived-people-changed')->assertSee('a partir del 02/01/2031');

        $this->travelTo(CarbonImmutable::parse('2028-02-01 12:00', 'Europe/Madrid'));
        Livewire::test(InteractionsRelationManager::class, $tab)
            ->callAction(TestAction::make('create')->table(), ['occurred_on' => '2028-02-01', 'kind' => 'call', 'body' => 'Siguen cerrados'])
            ->assertHasNoActionErrors()
            ->assertDispatched('contacts-archived-people-changed');
        $page->dispatch('contacts-archived-people-changed')->assertSee('a partir del 02/02/2031');
    }

    public function test_the_page_says_when_it_is_the_next_night(): void
    {
        app(OrganizationArchiveServiceInterface::class)->archive($this->shop);
        $this->travelTo(CarbonImmutable::parse('2030-03-04 12:00', 'Europe/Madrid'));

        Livewire::test(EditOrganization::class, ['record' => $this->shop->getRouteKey()])
            ->assertSee('Los datos de sus personas de contacto se borrarán la próxima noche.');
    }

    /** Counted from the next night: the panel says the day it would be from today */
    public function test_the_page_of_one_archived_nobody_knows_when_says_the_day_from_now(): void
    {
        DB::table('contacts_organizations')->where('id', $this->shop->id)->update(['status' => 'archived']);

        Livewire::test(EditOrganization::class, ['record' => $this->shop->getRouteKey()])
            ->assertSee('se borrarán a partir del 04/03/2030');
    }

    public function test_the_page_says_nothing_of_one_in_use_or_without_people(): void
    {
        Livewire::test(EditOrganization::class, ['record' => $this->shop->getRouteKey()])->assertDontSee('se borrarán');

        $this->shop->people()->delete();
        app(OrganizationArchiveServiceInterface::class)->archive($this->shop);

        Livewire::test(EditOrganization::class, ['record' => $this->shop->getRouteKey()])->assertDontSee('se borrarán');
    }
}
