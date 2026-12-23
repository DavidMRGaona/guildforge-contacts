<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use LogicException;
use Modules\Contacts\Domain\Enums\AgreementKind;
use Modules\Contacts\Domain\Enums\OrganizationType;
use Modules\Contacts\Infrastructure\Mail\AgreementMailSubjectTitleSource;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Tests\Support\Mail\MailSubjectTitleSourceTestCase;

/**
 * What a muted agreement is called now (core#1229): whoever sees the contacts reads them all, and
 * nobody else reads any, so the contract is checked with accounts that may.
 */
final class AgreementMailSubjectTitleSourceTest extends MailSubjectTitleSourceTestCase
{
    protected ?string $moduleName = 'contacts';

    protected function mailSubjectTitleSource(): MailSubjectTitleSourceInterface
    {
        return $this->app->make(AgreementMailSubjectTitleSource::class);
    }

    protected function createTitledSubject(UserModel $account): string
    {
        $this->allow($account, 'view_any');

        return $this->agreement()->id;
    }

    protected function changeSubjectTitle(string $id): string
    {
        AgreementModel::query()->findOrFail($id)->update(['title' => 'Descuento nuevo']);

        return 'Descuento nuevo';
    }

    protected function createTitledSubjectHiddenFrom(UserModel $account): string
    {
        throw new LogicException('Whoever reads one agreement reads them all.');
    }

    public function test_mail_subject_title_is_kept_from_whoever_may_not_read_it(): void
    {
        $id = $this->createTitledSubject(UserModel::factory()->create());

        $this->assertSame([], $this->mailSubjectTitleSource()->titles([$id], UserModel::factory()->create()));
    }

    public function test_mail_subject_title_is_decided_for_the_account_given_never_for_who_is_signed_in(): void
    {
        $reader = UserModel::factory()->create();
        $id = $this->createTitledSubject($reader);

        Auth::logout();
        $this->assertSame([$id => 'Descuento'], $this->mailSubjectTitleSource()->titles([$id], $reader));

        $this->actingAs($reader);
        $this->assertSame([], $this->mailSubjectTitleSource()->titles([$id], UserModel::factory()->create()));
    }

    public function test_only_whoever_sees_or_manages_the_contacts_reads_it(): void
    {
        $agreement = $this->agreement();

        foreach (['view_any', 'manage'] as $action) {
            $this->allow($staff = UserModel::factory()->create(), $action);
            $this->assertSame('Descuento', $this->mailSubjectTitleFor($staff, $agreement->id));
        }

        $this->assertNull($this->mailSubjectTitleFor(UserModel::factory()->create(), $agreement->id));
    }

    public function test_it_is_kept_from_whoever_no_longer_may_see_the_contacts(): void
    {
        $this->allow($account = UserModel::factory()->create(), 'view_any');
        $agreement = $this->agreement();
        $this->assertSame('Descuento', $this->mailSubjectTitleFor($account, $agreement->id));

        $account->roles()->detach();
        $this->app->make(AuthorizationServiceInterface::class)->invalidateCacheFor($account);

        $this->assertNull($this->mailSubjectTitleFor($account, $agreement->id));
    }

    private function agreement(): AgreementModel
    {
        return OrganizationModel::create(['name' => 'Tienda', 'type' => OrganizationType::Shop])
            ->agreements()->create(['title' => 'Descuento', 'kind' => AgreementKind::Discount]);
    }

    private function allow(UserModel $account, string $action): void
    {
        $permission = PermissionModel::query()->firstOrCreate(
            ['key' => 'contacts:contacts.'.$action],
            ['label' => $action, 'resource' => 'contacts', 'action' => $action, 'module' => 'contacts'],
        );
        $role = RoleModel::query()->create(['name' => 'role-'.Str::lower(Str::random(6)), 'display_name' => 'Rol de ejemplo']);
        $role->permissions()->attach($permission->id);
        $account->roles()->attach($role->id);
        $this->app->make(AuthorizationServiceInterface::class)->invalidateCacheFor($account);
    }
}
