<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Privacy;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use DateTimeImmutable;
use Modules\Contacts\Domain\Enums\OrganizationStatus;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;

/**
 * Until when the people of an archived organization are kept (contacts#37): the period of the site's
 * «Privacidad» page since it was archived, since the last note in its history or since the last person was
 * added, whichever is later, which the organization keeps written down. The only answer to that question: what the panel says and what the nightly run goes by.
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
        $movedAt = $organization->status === OrganizationStatus::Archived ? $organization->last_movement_at : null;
        $day = $this->timezone->displayDayRange($this->timezone->toDisplay($movedAt ?? now()))[0];

        // The day it happened counts whole, so nobody goes some hours early
        return $this->period()?->after($this->timezone->toDisplay($day))->modify('+1 day');
    }

    /**
     * @throws RetentionPolicyUnavailableException
     */
    public function isOver(OrganizationModel $organization): bool
    {
        if ($organization->status !== OrganizationStatus::Archived || $organization->last_movement_at === null) {
            return false;
        }

        $day = $this->endsOn($organization);

        return $day instanceof DateTimeImmutable && $day <= $this->timezone->today();
    }
}
