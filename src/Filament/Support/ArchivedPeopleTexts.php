<?php

declare(strict_types=1);

namespace Modules\Contacts\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use DateTimeImmutable;
use Modules\Contacts\Domain\Enums\OrganizationStatus;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Privacy\ArchivedPeopleRetention;

/**
 * What the panel says of the people of an archived organization, who are erased some time later
 * (contacts#37). Without a day when the period cannot be read now.
 */
final readonly class ArchivedPeopleTexts
{
    /** Livewire event of the tabs, so the page around them says the new day */
    public const string CHANGED = 'contacts-archived-people-changed';

    private const string TEXTS = 'contacts::contacts.archived_people.';

    public function __construct(
        private ArchivedPeopleRetention $retention,
        private TimezoneServiceInterface $timezone,
    ) {}

    /** For the dialog that archives it */
    public function onArchiving(OrganizationModel $organization): string
    {
        return implode(' ', [
            __('contacts::contacts.actions.archive_description'),
            $this->whenTheyGo($organization),
            __(self::TEXTS.'everywhere'),
            __(self::TEXTS.'how_to_avoid'),
        ]);
    }

    /** For its page; null when nobody is going */
    public function onPage(OrganizationModel $organization): ?string
    {
        return $organization->status === OrganizationStatus::Archived && $organization->people()->exists()
            ? __(self::TEXTS.'archived').' '.$this->whenTheyGo($organization).' '.__(self::TEXTS.'how_to_avoid')
            : null;
    }

    private function whenTheyGo(OrganizationModel $organization): string
    {
        try {
            $day = $this->retention->endsOn($organization);
        } catch (RetentionPolicyUnavailableException) {
            $day = null;
        }

        return match (true) {
            ! $day instanceof DateTimeImmutable => __(self::TEXTS.'some_day'),
            $day <= $this->timezone->today() => __(self::TEXTS.'next_night'),
            default => __(self::TEXTS.'from', ['date' => $day->format('d/m/Y')]),
        };
    }
}
