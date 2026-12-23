<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Contacts\Filament\Support\AgreementTable;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Whoever is responsible for an agreement goes by the public name, or by the account name when there
 * is none, as the core's PublicName::isMissing() says.
 */
final class ResponsibleNameTest extends ModuleTestCase
{
    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    public function test_the_public_name_goes_first(): void
    {
        $this->assertSame('Ana', AgreementTable::userName(UserModel::factory()->create(['name' => 'Ana Account', 'display_name' => 'Ana'])));
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['   '])]
    #[TestWith(["\u{A0}"])]
    #[TestWith(["\t\u{A0}\u{3000} "])]
    public function test_without_a_public_name_it_is_the_account_name(?string $none): void
    {
        $this->assertSame('Ana Account', AgreementTable::userName(UserModel::factory()->create(['name' => 'Ana Account', 'display_name' => $none])));
    }
}
