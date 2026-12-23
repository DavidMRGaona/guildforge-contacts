<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Mail;

use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use Illuminate\Support\Facades\DB;

/**
 * An agreement as the core knows it in mails and bell notices, so a deleted one is forgotten:
 * nothing keeps its name or links to a page that is gone (#33).
 */
final class AgreementMailSubject
{
    public const string TYPE = 'contacts.agreement';

    public static function of(string $id, string $title): MailSubjectDTO
    {
        return new MailSubjectDTO(self::TYPE, $id, $title, 'contacts::contacts.agreement_review.subject');
    }

    /**
     * Only once the deletion is committed: a rolled-back one keeps everything.
     */
    public static function forget(string ...$ids): void
    {
        DB::afterCommit(static function () use ($ids): void {
            $subjects = app(MailSubjectMuteServiceInterface::class);

            foreach ($ids as $id) {
                $subjects->forgetSubject(self::TYPE, $id);
            }
        });
    }
}
