<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Legal\Enums\RetentionLabel;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Modules\Contacts\Application\Services\OrganizationArchiveServiceInterface;
use Modules\Contacts\Console\Commands\EraseArchivedPeopleCommand;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Tests\Support\Legal\PrivacyPolicyPiecesTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * What the privacy policy says of the contacts (contacts#51), against what the module does.
 */
final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
{
    protected ?string $moduleName = 'contacts';

    public function test_the_policy_is_written_with_the_text_of_the_module(): void
    {
        $policy = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertContains('contacts', $policy->ownTextModules);
        $this->assertNotContains('contacts', $policy->reserveModules);
        $this->assertNotContains('contacts', array_map(static fn ($gap): string => $gap->module, $policy->gaps));

        foreach (['<h3>Contactos de otras organizaciones</h3>', 'Datos de contacto de otras organizaciones:', 'los contactos'] as $said) {
            $this->assertStringContainsString($said, $policy->html);
        }
    }

    /**
     * The person, what was talked with them and what names them in the other notes go with the period the
     * site chose, and only that one; the organization and its agreements stay.
     */
    public function test_the_people_of_an_archived_organization_go_when_the_policy_says(): void
    {
        $said = $this->policyPieces()->retention[0]->text;
        $this->assertStringContainsString('durante '.RetentionLabel::ArchivedContacts->token().' desde que se archiva', $said);
        $this->assertStringContainsString('Después se borran esas personas, lo hablado con ellas y lo que las nombra en las demás notas', $said);
        $this->assertStringContainsString('La organización y sus acuerdos se conservan.', $said);

        $this->app->make(Kernel::class)->registerCommand($this->app->make(EraseArchivedPeopleCommand::class));
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::ArchivedContacts, 3));
        $this->travelTo('2027-01-10 12:00:00');
        $shop = OrganizationModel::query()->create(['name' => 'Tienda', 'type' => 'shop', 'notes' => 'Preguntar a Marta García']);
        $marta = $shop->people()->create(['name' => 'Marta García', 'email' => 'marta@example.test']);
        $talk = $shop->interactions()->create(['occurred_on' => '2027-01-09', 'kind' => 'call', 'body' => 'Está de viaje', 'person_id' => $marta->id]);
        $shop->agreements()->create(['title' => 'Descuento', 'kind' => 'discount']);
        $this->app->make(OrganizationArchiveServiceInterface::class)->archive($shop);

        $this->travelTo('2030-01-09 12:00:00');
        Artisan::call(EraseArchivedPeopleCommand::class);
        $this->assertDatabaseCount('contacts_people', 1);

        $this->travelTo('2030-01-12 12:00:00');
        Artisan::call(EraseArchivedPeopleCommand::class);
        $this->assertDatabaseCount('contacts_people', 0);
        $this->assertSame('', $talk->refresh()->body);
        $this->assertStringNotContainsString('Marta', (string) $shop->refresh()->notes);
        $this->assertSame(1, $shop->agreements()->count());
    }
}
