<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Domain\Enums\AgreementKind;
use Modules\Contacts\Domain\Enums\InteractionKind;
use Modules\Contacts\Domain\Enums\OrganizationType;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\PersonalData\TeamPersonalDataSource;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class TeamPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    protected ?string $moduleName = 'contacts';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(TeamPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $shop = OrganizationModel::query()->create(['name' => 'Tienda', 'type' => OrganizationType::Shop]);
        $shop->interactions()->create(['occurred_on' => '2026-11-10', 'kind' => InteractionKind::Call, 'body' => 'Pedro Ruiz pide tiempo', 'author_id' => $subject->userId()]);
        $shop->agreements()->create(['title' => 'Taller de Pedro Ruiz', 'kind' => AgreementKind::Discount, 'review_on' => '2027-02-01', 'responsible_id' => $subject->userId()]);
        $shop->links()->create(['record_type' => 'core.event', 'record_id' => 'abc', 'created_by' => $subject->userId()]);
    }

    protected function personalDataTables(): array
    {
        return ['contacts_interactions', 'contacts_agreements', 'contacts_links'];
    }

    public function test_the_copy_never_holds_what_was_written_about_others(): void
    {
        $user = UserModel::factory()->create();
        $subject = PersonalDataSubject::forAccount((string) $user->id);
        $this->seedPersonalData($subject, PersonalDataPerson::make());

        $export = $this->personalDataSource()->exportFor($subject);
        $exported = json_encode([$export->data, $export->records], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach (['10/11/2026', 'Llamada', 'Descuento', '01/02/2027'] as $theirs) {
            $this->assertStringContainsString($theirs, $exported);
        }
        $this->assertStringNotContainsString('Pedro', $exported);
        $this->assertStringNotContainsString('Tienda', $exported);
    }

    public function test_erasing_takes_the_account_away_and_keeps_the_rest(): void
    {
        $user = UserModel::factory()->create();
        $subject = PersonalDataSubject::forAccount((string) $user->id);
        $this->seedPersonalData($subject, PersonalDataPerson::make());

        $erasure = DB::transaction(fn () => $this->personalDataSource()->eraseFor($subject));

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $erasure->outcome);
        $this->assertDatabaseHas('contacts_interactions', ['author_id' => null, 'body' => 'Pedro Ruiz pide tiempo']);
        $this->assertDatabaseHas('contacts_agreements', ['responsible_id' => null, 'title' => 'Taller de Pedro Ruiz']);
        $this->assertDatabaseHas('contacts_links', ['created_by' => null, 'record_id' => 'abc']);
        $this->assertTrue($this->personalDataSource()->exportFor($subject)->isEmpty());
    }
}
