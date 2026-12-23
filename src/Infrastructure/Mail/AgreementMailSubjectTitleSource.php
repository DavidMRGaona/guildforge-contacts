<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Mail;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;

/**
 * What the agreements somebody muted are called now (core#1229), ended or not: only for whoever may
 * see the contacts, the same who see any agreement.
 */
final readonly class AgreementMailSubjectTitleSource implements MailSubjectTitleSourceInterface
{
    public function type(): string
    {
        return AgreementMailSubject::TYPE;
    }

    public function titles(array $ids, Authenticatable $account): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));

        if ($ids === [] || ! $account instanceof UserModel || ! Gate::forUser($account)->allows('viewAny', AgreementModel::class)) {
            return [];
        }

        $titles = [];

        foreach (AgreementModel::query()->whereKey($ids)->get(['id', 'title']) as $agreement) {
            $titles[$agreement->id] = $agreement->title;
        }

        return $titles;
    }
}
