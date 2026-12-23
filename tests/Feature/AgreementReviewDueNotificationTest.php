<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Feature;

use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationItemDTO;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Contacts\Domain\Enums\AgreementKind;
use Modules\Contacts\Domain\Enums\OrganizationType;
use Modules\Contacts\Filament\Resources\AgreementResource;
use Modules\Contacts\Filament\Resources\OrganizationResource;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\PersonalData\PeoplePersonalDataSource;
use Modules\Contacts\Notifications\AgreementReviewDueNotification;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

final class AgreementReviewDueNotificationTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'contacts';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([OrganizationResource::class, AgreementResource::class]);
    }

    private function agreement(string $title = 'Descuento', string $organization = 'Tienda'): AgreementModel
    {
        return OrganizationModel::create(['name' => $organization, 'type' => OrganizationType::Shop])
            ->agreements()->create(['title' => $title, 'kind' => AgreementKind::Discount, 'review_on' => '2030-03-05']);
    }

    public function test_the_category_is_registered_for_mail_and_the_site(): void
    {
        $category = app(MailCategoryRegistryInterface::class)->find('contacts.agreement-review');

        $this->assertNotNull($category);
        $this->assertTrue($category->site);
        $this->assertTrue($category->digestible);
    }

    public function test_it_declares_its_category_channels_and_digest_line(): void
    {
        $notification = AgreementReviewDueNotification::forAgreement($this->agreement());

        $this->assertSame('contacts.agreement-review', $notification->mailCategory());
        $this->assertSame(['mail', HasSiteNotification::CHANNEL], $notification->via(new UserModel));
    }

    public function test_the_bell_notice_links_to_the_agreement_page_in_the_panel(): void
    {
        $agreement = $this->agreement();
        $notice = AgreementReviewDueNotification::forAgreement($agreement)->toSiteNotification(new UserModel);

        $this->assertNotNull($notice);
        $this->assertStringContainsString('Descuento', $notice->title);
        $this->assertStringContainsString('Tienda', $notice->title);
        $this->assertStringStartsWith('/', $notice->url);
        $this->assertStringContainsString($agreement->id, $notice->url);
    }

    public function test_the_bell_notice_is_dropped_when_the_agreement_is_gone_or_ended(): void
    {
        $agreement = $this->agreement();
        $notification = AgreementReviewDueNotification::forAgreement($agreement);

        $this->assertTrue($notification->shouldSend(new UserModel, 'mail'));

        $agreement->update(['status' => 'ended']);
        $this->assertNull($notification->toSiteNotification(new UserModel));
        $this->assertFalse($notification->shouldSend(new UserModel, 'mail'));

        $agreement->delete();
        $this->assertNull($notification->toSiteNotification(new UserModel));
        $this->assertFalse($notification->shouldSend(new UserModel, 'mail'));
    }

    public function test_a_title_changed_while_it_waited_is_told_as_it_is_now(): void
    {
        $agreement = $this->agreement('Taller de Marta García');
        $notification = AgreementReviewDueNotification::forAgreement($agreement);
        $agreement->update(['title' => 'Taller de [dato retirado]']);
        $user = new UserModel(['name' => 'Ana']);

        $this->assertStringNotContainsString('Marta', serialize($notification));
        $notice = $notification->toSiteNotification($user);
        $this->assertNotNull($notice);
        $this->assertStringNotContainsString('Marta', $notice->title);
        $this->assertStringNotContainsString('Marta', $notification->mailDigestLine($user)->text);
        $this->assertStringNotContainsString('Marta', $notification->toMail($user)->subject);
        $this->assertStringNotContainsString('Marta', $notification->mailSubject()->label);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_deleted_agreement_takes_its_notices_along(bool $withItsOrganization): void
    {
        $admin = UserModel::factory()->admin()->create();
        $deleted = $this->agreement();
        $kept = $this->agreement('Local', 'Ateneo');
        $admin->notify(AgreementReviewDueNotification::forAgreement($deleted));
        $admin->notify(AgreementReviewDueNotification::forAgreement($kept));
        $this->assertBellIsAbout($admin, 'Descuento', 'Local');

        $withItsOrganization ? $deleted->organization->delete() : $deleted->delete();

        $this->assertBellIsAbout($admin, 'Local');
    }

    public function test_nothing_goes_out_about_an_agreement_deleted_while_it_waited(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $agreement = $this->agreement();
        $waiting = AgreementReviewDueNotification::forAgreement($agreement);
        $this->assertTrue($waiting->shouldSend($admin, 'mail'));

        $agreement->delete();
        $sent = [];
        Event::listen(static function (NotificationSent $event) use (&$sent): void {
            $sent[] = $event->channel;
        });
        $admin->notify($waiting);

        $this->assertSame([], $sent);
        $this->assertBellIsAbout($admin);
    }

    public function test_erasing_who_a_title_named_takes_everything_kept_with_that_title(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $named = $this->agreement('Taller de Marta García');
        $kept = $this->agreement('Local', 'Ateneo');
        $named->organization->people()->create(['name' => 'Marta García', 'email' => 'marta@example.test']);

        foreach ([$named, $kept] as $agreement) {
            $admin->notify(AgreementReviewDueNotification::forAgreement($agreement));
            app(MailSubjectMuteServiceInterface::class)->mute($admin, AgreementReviewDueNotification::forAgreement($agreement)->mailSubject());
        }

        $this->eraseMarta();

        $this->assertBellIsAbout($admin, 'Local');
        $this->assertSame([$kept->id], DB::table('user_mail_subject_mutes')->pluck('subject_id')->all());
    }

    public function test_an_erasure_fails_when_what_was_told_cannot_be_forgotten(): void
    {
        $named = $this->agreement('Taller de Marta García');
        $named->organization->people()->create(['name' => 'Marta García', 'email' => 'marta@example.test']);
        $this->mock(MailSubjectMuteServiceInterface::class)->shouldReceive('forgetSubject')->andThrow(new RuntimeException('down'));

        try {
            $this->eraseMarta();
            $this->fail('It looked done.');
        } catch (RuntimeException $exception) {
            $this->assertSame('down', $exception->getMessage());
        }

        $this->assertSame('Taller de Marta García', $named->refresh()->title);
    }

    private function eraseMarta(): void
    {
        DB::transaction(static fn () => app(PeoplePersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail('marta@example.test')));
    }

    public function test_an_organization_without_agreements_is_deleted_as_before(): void
    {
        $organization = OrganizationModel::create(['name' => 'Tienda', 'type' => OrganizationType::Shop]);

        $this->assertTrue($organization->delete());
    }

    public function test_a_deletion_that_is_rolled_back_keeps_the_notices(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $agreement = $this->agreement();
        $admin->notify(AgreementReviewDueNotification::forAgreement($agreement));

        try {
            DB::transaction(static function () use ($agreement): void {
                $agreement->delete();

                throw new RuntimeException('undone');
            });
        } catch (RuntimeException) {
            // Expected
        }

        $this->assertBellIsAbout($admin, 'Descuento');
    }

    private function assertBellIsAbout(UserModel $user, string ...$agreements): void
    {
        $titles = array_map(
            static fn (SiteNotificationItemDTO $notice): string => $notice->title,
            app(SiteNotificationServiceInterface::class)->latest($user, 10),
        );

        $this->assertCount(count($agreements), $titles);

        foreach ($agreements as $agreement) {
            $this->assertStringContainsString($agreement, implode("\n", $titles));
        }
    }

    public function test_the_mail_names_the_agreement_and_escapes_what_people_wrote(): void
    {
        $agreement = $this->agreement('[Oferta](http://evil.test) *grande*', 'Tienda_[x]');
        $user = new UserModel(['name' => 'Ana']);
        $mail = AgreementReviewDueNotification::forAgreement($agreement)->toMail($user);

        $text = $mail->subject.' '.implode(' ', array_map(strval(...), $mail->introLines));

        $this->assertStringContainsString('05/03/2030', $text);
        $this->assertStringContainsString('\[Oferta\]\(http://evil\.test\)', $text);
        $this->assertStringContainsString('\*grande\*', $text);
        $this->assertStringContainsString('Tienda\_\[x\]', $text);
        $this->assertStringContainsString($agreement->id, (string) $mail->actionUrl);
    }

    public function test_the_digest_line_has_the_plain_text_and_an_absolute_link(): void
    {
        $agreement = $this->agreement('[Oferta](x)');
        $line = AgreementReviewDueNotification::forAgreement($agreement)->mailDigestLine(new UserModel);

        $this->assertStringContainsString('[Oferta](x)', $line->text);
        $this->assertStringStartsWith('http', (string) $line->url);
    }
}
