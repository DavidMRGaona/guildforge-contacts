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
     * The person and what was talked with them go with the period the site chose, and only that one. The other
     * notes lose the full name, the address and the telephone, and nothing else of what they say.
     */
    public function test_the_people_of_an_archived_organization_go_when_the_policy_says(): void
    {
        $said = $this->policyPieces()->retention[0]->text;
        $this->assertStringContainsString('durante '.RetentionLabel::ArchivedContacts->token().' desde que se archiva', $said);
        $this->assertStringContainsString('Después se borran esas personas y lo hablado con ellas, y se quitan de las demás notas su nombre completo, su correo y su teléfono, salvo los que también consten en otra ficha de contacto y los números que no se distingan con seguridad de otras cifras.', $said);
        $this->assertStringContainsString('La organización y sus acuerdos se conservan.', $said);

        $this->app->make(Kernel::class)->registerCommand($this->app->make(EraseArchivedPeopleCommand::class));
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::ArchivedContacts, 3));
        $this->travelTo('2027-01-10 12:00:00');
        $shop = OrganizationModel::query()->create(['name' => 'Tienda', 'type' => 'shop', 'notes' => 'Marta García (marta@example.test, 612 345 678) abre los lunes. Marta prefiere el correo']);
        $marta = $shop->people()->create(['name' => 'Marta García', 'email' => 'marta@example.test', 'phone' => '612345678']);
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
        $this->assertSame('[dato retirado] ([dato retirado], [dato retirado]) abre los lunes. Marta prefiere el correo', $shop->refresh()->notes);
        $this->assertSame(1, $shop->agreements()->count());
    }

    /**
     * «salvo los que también consten en otra ficha de contacto»: the card and what was talked go all the same
     */
    public function test_somebody_who_is_in_another_organization_too_keeps_only_what_the_policy_says(): void
    {
        $this->app->make(Kernel::class)->registerCommand($this->app->make(EraseArchivedPeopleCommand::class));
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->travelTo('2027-01-10 12:00:00');
        $shop = OrganizationModel::query()->create(['name' => 'Tienda', 'type' => 'shop', 'notes' => 'Marta García, 612 345 678']);
        $marta = $shop->people()->create(['name' => 'Marta García', 'phone' => '612345678']);
        $talk = $shop->interactions()->create(['occurred_on' => '2027-01-09', 'kind' => 'call', 'body' => 'Está de viaje', 'person_id' => $marta->id]);
        $other = OrganizationModel::query()->create(['name' => 'Otra tienda', 'type' => 'shop'])->people()->create(['name' => 'Marta García']);
        $this->app->make(OrganizationArchiveServiceInterface::class)->archive($shop);

        $this->travelTo('2030-01-12 12:00:00');
        Artisan::call(EraseArchivedPeopleCommand::class);

        $this->assertDatabaseMissing('contacts_people', ['id' => $marta->id]);
        $this->assertDatabaseHas('contacts_people', ['id' => $other->id]);
        $this->assertSame('', $talk->refresh()->body);
        $this->assertSame('Marta García, [dato retirado]', $shop->refresh()->notes);
    }
}
