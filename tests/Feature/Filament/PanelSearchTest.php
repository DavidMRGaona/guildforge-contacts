<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\Filament;

use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Modules\Contacts\Domain\Enums\AgreementStatus;
use Modules\Contacts\Domain\Enums\OrganizationStatus;
use Modules\Contacts\Domain\Enums\OrganizationType;
use Modules\Contacts\Filament\Resources\AgreementResource;
use Modules\Contacts\Filament\Resources\OrganizationResource;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Filament\AdminPanel;
use Tests\Support\Filament\AssertsGlobalSearchConvention;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The panel search (Cmd/Ctrl+K) finds organizations and agreements (contacts#26): organizations
 * by what their list searches (name, email, people) plus the website, agreements by title and
 * organization, each with what tells two results apart.
 */
final class PanelSearchTest extends ModuleTestCase
{
    use AssertsGlobalSearchConvention;
    use CreatesUsersWithPermissions;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([OrganizationResource::class, AgreementResource::class]);
        $this->actingAsPanelAdmin();
    }

    public function test_every_resource_says_how_the_panel_search_finds_it(): void
    {
        $this->assertPanelResourcesDeclareGlobalSearch('Modules\\Contacts\\');
    }

    public function test_an_organization_is_found_by_its_name_with_its_type_and_status(): void
    {
        $this->organization('Dados y Dragones', OrganizationType::Shop);

        $result = $this->only($this->search('dragones'), OrganizationResource::class);

        $this->assertSame('Dados y Dragones', $this->title($result));
        $this->assertSame([
            __('contacts::contacts.fields.type') => OrganizationType::Shop->label(),
            __('contacts::contacts.fields.status') => OrganizationStatus::Active->label(),
        ], $result->details);
    }

    public function test_an_organization_is_found_by_its_email_and_website(): void
    {
        $this->organization('Dados y Dragones', email: 'hola@dadosydragones.test', website: 'https://dadosydragones.test');

        $this->assertSame(['Dados y Dragones'], $this->titles($this->search('hola@dados'), OrganizationResource::class));
        $this->assertSame(['Dados y Dragones'], $this->titles($this->search('https://dadosydragones'), OrganizationResource::class));
    }

    public function test_an_organization_is_found_by_one_of_its_people(): void
    {
        $organization = $this->organization('Dados y Dragones');
        PersonModel::create(['organization_id' => $organization->id, 'name' => 'Lucía Prado', 'email' => 'lucia@dadosydragones.test']);

        $this->assertSame(['Dados y Dragones'], $this->titles($this->search('Lucía'), OrganizationResource::class));
        $this->assertSame(['Dados y Dragones'], $this->titles($this->search('lucia@'), OrganizationResource::class));
    }

    public function test_an_archived_organization_is_found_and_says_so(): void
    {
        $this->organization('Ludoteca cerrada', status: OrganizationStatus::Archived);

        $result = $this->only($this->search('Ludoteca'), OrganizationResource::class);

        $this->assertSame(OrganizationStatus::Archived->label(), $result->details[__('contacts::contacts.fields.status')]);
    }

    public function test_an_agreement_is_found_by_its_title_and_by_its_organization(): void
    {
        $organization = $this->organization('Dados y Dragones');
        AgreementModel::create(['organization_id' => $organization->id, 'title' => 'Descuento para socios', 'kind' => 'discount', 'status' => AgreementStatus::Active]);

        $result = $this->only($this->search('Descuento'), AgreementResource::class);

        $this->assertSame('Descuento para socios', $this->title($result));
        $this->assertSame([
            __('contacts::contacts.fields.organization') => 'Dados y Dragones',
            __('contacts::contacts.fields.status') => AgreementStatus::Active->label(),
        ], $result->details);
        $this->assertSame(['Descuento para socios'], $this->titles($this->search('Dados y'), AgreementResource::class));
    }

    public function test_whoever_may_only_view_contacts_opens_the_record_page(): void
    {
        $this->actingAs($this->editorWithPermissions(['contacts:contacts.view_any']));
        $organization = $this->organization('Dados y Dragones');

        $result = $this->only($this->search('Dados'), OrganizationResource::class);

        $this->assertSame(OrganizationResource::getUrl('view', ['record' => $organization]), $result->url);
    }

    public function test_nobody_without_the_contacts_permissions_finds_them(): void
    {
        $this->actingAs($this->editorWithPermissions(['events.view_any']));
        $this->organization('Dados y Dragones');

        $this->assertSame([], $this->titles($this->search('Dados'), OrganizationResource::class));
    }

    private function organization(
        string $name,
        OrganizationType $type = OrganizationType::Other,
        OrganizationStatus $status = OrganizationStatus::Active,
        ?string $email = null,
        ?string $website = null,
    ): OrganizationModel {
        return OrganizationModel::create(['name' => $name, 'type' => $type, 'status' => $status, 'email' => $email, 'website' => $website]);
    }

    /**
     * @return array<string, list<GlobalSearchResult>>
     */
    private function search(string $query): array
    {
        $provider = AdminPanel::get()->getGlobalSearchProvider();
        $this->assertNotNull($provider);
        $results = $provider->getResults($query);
        $this->assertNotNull($results);

        $groups = [];

        foreach ($results->getCategories() as $group => $groupResults) {
            $groups[(string) $group] = array_values(array_filter(
                $groupResults instanceof Collection ? $groupResults->all() : (array) $groupResults,
                static fn (mixed $result): bool => $result instanceof GlobalSearchResult,
            ));
        }

        return $groups;
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<OrganizationResource|AgreementResource>  $resource
     * @return list<GlobalSearchResult>
     */
    private function group(array $results, string $resource): array
    {
        return $results[mb_ucfirst($resource::getPluralModelLabel())] ?? [];
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<OrganizationResource|AgreementResource>  $resource
     * @return list<string>
     */
    private function titles(array $results, string $resource): array
    {
        return array_map($this->title(...), $this->group($results, $resource));
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<OrganizationResource|AgreementResource>  $resource
     */
    private function only(array $results, string $resource): GlobalSearchResult
    {
        $group = $this->group($results, $resource);
        $this->assertCount(1, $group);

        return $group[0];
    }

    private function title(GlobalSearchResult $result): string
    {
        return $result->title instanceof Htmlable ? $result->title->toHtml() : $result->title;
    }
}
