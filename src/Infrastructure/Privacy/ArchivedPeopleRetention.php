<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Privacy;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use DateTimeImmutable;
use DateTimeInterface;
use Modules\Contacts\Domain\Enums\OrganizationStatus;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;

/**
 * Until when the people of an archived organization are kept (contacts#37): the period of the site's
 * «Privacidad» page since it was archived, since the last note in its history or since the last person was
 * added, whichever is later. The only answer to that question: what the panel says and what the nightly run goes by.
 *
 * The policy is read on every call. When it cannot be read the exception goes up, so nothing is erased.
 */
final readonly class ArchivedPeopleRetention
{
    public function __construct(
        private RetentionPolicyInterface $policy,
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * @throws RetentionPolicyUnavailableException
     */
    public function period(): ?RetentionPeriod
    {
        return $this->policy->period(RetentionPeriodKey::ArchivedContacts);
    }

    /**
     * The first day its people are no longer kept, in the display zone; null without a period. That of an
     * organization in use, or archived nobody knows since when, is the one it would be if it were archived now.
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function endsOn(OrganizationModel $organization): ?DateTimeImmutable
    {
        // The day it happened counts whole, so nobody goes some hours early
        return $this->period()?->after($this->lastActivityOn($organization))->modify('+1 day');
    }

    /**
     * @throws RetentionPolicyUnavailableException
     */
    public function isOver(OrganizationModel $organization): bool
    {
        if ($organization->status !== OrganizationStatus::Archived || $organization->archived_at === null) {
            return false;
        }

        $day = $this->endsOn($organization);

        return $day instanceof DateTimeImmutable && $day <= $this->timezone->today();
    }

    /** Midnight of the day, in the display zone */
    private function lastActivityOn(OrganizationModel $organization): DateTimeImmutable
    {
        $archivedAt = $organization->status === OrganizationStatus::Archived ? $organization->archived_at : null;
        $days = [$this->dayOf($archivedAt ?? now())];

        // An old conversation may be written down today, and one of tomorrow too
        $written = $organization->interactions()->whereNotNull('created_at')->orderByDesc('created_at')->first(['created_at']);
        $held = $organization->interactions()->orderByDesc('occurred_on')->first(['occurred_on']);
        // Nobody added today goes tonight because the organization was archived years ago
        $added = $organization->people()->whereNotNull('created_at')->orderByDesc('created_at')->first(['created_at']);

        if ($written instanceof InteractionModel && $written->created_at !== null) {
            $days[] = $this->dayOf($written->created_at);
        }

        if ($held instanceof InteractionModel) {
            // A calendar day, never converted
            $days[] = $held->occurred_on->format('Y-m-d');
        }

        if ($added instanceof PersonModel && $added->created_at !== null) {
            $days[] = $this->dayOf($added->created_at);
        }

        return $this->timezone->toDisplay($this->timezone->displayDayRange(max($days))[0]);
    }

    private function dayOf(DateTimeInterface $instant): string
    {
        return $this->timezone->format($instant, 'Y-m-d');
    }
}
