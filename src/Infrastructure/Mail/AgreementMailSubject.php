<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Mail;

use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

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
     * What anybody keeps of these agreements: who muted them, the lines waiting for the daily summary and
     * the notices of the bell, which all hold their title. In the caller's transaction, and failing with it.
     */
    public static function forget(string ...$ids): void
    {
        $subjects = app(MailSubjectMuteServiceInterface::class);

        foreach ($ids as $id) {
            $subjects->forgetSubject(self::TYPE, $id);
        }
    }

    /**
     * Only once the deletion is committed: a rolled-back one keeps everything.
     */
    public static function forgetOnceDeleted(string ...$ids): void
    {
        DB::afterCommit(static function () use ($ids): void {
            foreach ($ids as $id) {
                // The agreement is already gone: a failure here never looks like it was not deleted
                try {
                    self::forget($id);
                } catch (Throwable $exception) {
                    Log::error('Could not forget the notices of a deleted agreement.', [
                        'agreement_id' => $id,
                        'exception' => $exception::class,
                    ]);
                }
            }
        });
    }
}
