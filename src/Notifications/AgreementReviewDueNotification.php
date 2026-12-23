<?php

declare(strict_types=1);

namespace Modules\Contacts\Notifications;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailDigestLine;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailDigestLineDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Notifications\Support\EscapesMarkdown;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Contacts\ContactsServiceProvider;
use Modules\Contacts\Filament\Resources\AgreementResource;
use Modules\Contacts\Infrastructure\Mail\AgreementMailSubject;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;

/**
 * Tells whoever looks after the contacts that an agreement reaches its review day. It only carries the
 * agreement's id: its title may name somebody, so it is read again when each notice is
 * delivered, and nothing goes out once the agreement is gone or has ended.
 */
final class AgreementReviewDueNotification extends Notification implements HasMailCategory, HasMailDigestLine, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $agreementId) {}

    public static function forAgreement(AgreementModel $agreement): self
    {
        return new self($agreement->id);
    }

    /**
     * Asked when each channel delivers: nothing is sent, nor kept for the daily summary, where nobody
     * would take it away.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->openAgreement() instanceof AgreementModel;
    }

    public function mailCategory(): string
    {
        return ContactsServiceProvider::MAIL_AGREEMENT_REVIEW;
    }

    public function mailSubject(): MailSubjectDTO
    {
        return AgreementMailSubject::of($this->agreementId, $this->agreement()->title);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $agreement = $this->agreement();
        $name = is_string($notifiable->name ?? null) ? $notifiable->name : '';

        return (new MailMessage)
            ->subject(__('contacts::contacts.agreement_review.mail.subject', ['agreement' => $agreement->title]))
            ->greeting(__('contacts::contacts.agreement_review.mail.greeting', ['name' => EscapesMarkdown::escape($name)]))
            ->line(__('contacts::contacts.agreement_review.mail.body', [
                'agreement' => EscapesMarkdown::escape($agreement->title),
                'organization' => EscapesMarkdown::escape($agreement->organization->name),
                'date' => $this->reviewDateOf($agreement),
            ]))
            ->line(__('contacts::contacts.agreement_review.mail.hint'))
            ->action(__('contacts::contacts.agreement_review.mail.action'), $this->url(absolute: true));
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        $agreement = $this->openAgreement();

        if (! $agreement instanceof AgreementModel) {
            return null;
        }

        return new SiteNotificationDTO(
            title: $this->text($agreement),
            url: $this->url(absolute: false),
            icon: 'file-text',
        );
    }

    public function mailDigestLine(object $notifiable): MailDigestLineDTO
    {
        return new MailDigestLineDTO($this->text($this->agreement()), $this->url(absolute: true));
    }

    private function text(AgreementModel $agreement): string
    {
        return __('contacts::contacts.agreement_review.notice', [
            'agreement' => $agreement->title,
            'organization' => $agreement->organization->name,
            'date' => $this->reviewDateOf($agreement),
        ]);
    }

    private function reviewDateOf(AgreementModel $agreement): string
    {
        return $agreement->review_on?->format('d/m/Y') ?? '';
    }

    private function openAgreement(): ?AgreementModel
    {
        $agreement = AgreementModel::query()->with('organization')->find($this->agreementId);

        return $agreement instanceof AgreementModel && $agreement->status->isOpen() ? $agreement : null;
    }

    /** Failing when it is gone: tried again, shouldSend() stops it */
    private function agreement(): AgreementModel
    {
        return AgreementModel::query()->with('organization')->findOrFail($this->agreementId);
    }

    private function url(bool $absolute): string
    {
        return AgreementResource::getUrl('view', ['record' => $this->agreementId], isAbsolute: $absolute, panel: 'admin');
    }
}
