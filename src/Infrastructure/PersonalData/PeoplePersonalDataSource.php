<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;

/**
 * The contact people of outside organizations, for the core's personal data contract (contacts#29):
 * their cards, the history with them, the contact details of an organization when they are theirs, and
 * what the other texts of the module say of them. They seldom have an account: they are told by their
 * address alone, that of an account only when it is verified.
 *
 * Organizations are left out: their name, website and address are of an entity.
 */
final readonly class PeoplePersonalDataSource implements PersonalDataSourceInterface
{
    private const string TEXTS = 'contacts::personal_data.people.';

    public function __construct(
        private ContactsEraser $eraser,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function key(): string
    {
        return 'contacts.people';
    }

    public function label(): string
    {
        return __(self::TEXTS.'label');
    }

    public function describe(): array
    {
        return array_map(
            static fn (string $category): PersonalDataCategoryDTO => new PersonalDataCategoryDTO(
                __(self::TEXTS."categories.{$category}.label"),
                __(self::TEXTS."categories.{$category}.purpose"),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
            ['card', 'history'],
        );
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $email = $subject->email();

        if ($email === null) {
            return PersonalDataExportDTO::nothing();
        }

        $contacts = ContactsOfSubject::withAddress($email);

        if ($contacts->isShared()) {
            $this->warnOfShared('copy', $subject, $contacts->people->count());
            $notice = __(self::TEXTS.'shared.copy');

            return PersonalDataExportDTO::needsReview(
                $notice,
                new PersonalDataRecordDTO($this->label(), [__(self::TEXTS.'notice') => $notice]),
                $this->noteOfShared($contacts->people->count()),
            );
        }

        $people = $contacts->people->map(fn (PersonModel $person): array => $this->personData($person, $contacts))->all();
        $entries = InteractionModel::query()
            ->with('organization')
            ->whereIn('person_id', $contacts->people->modelKeys())
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get();
        $history = $entries->map(fn (InteractionModel $entry): array => $this->entryData($entry, $contacts))->all();
        $changes = $this->eraser->changesFor($contacts);
        $organizations = [];

        foreach ($changes->organizations as $id => $changed) {
            $organization = OrganizationModel::query()->find($id);

            if (! $organization instanceof OrganizationModel) {
                continue;
            }

            $details = array_filter([
                'email' => array_key_exists('email', $changed) ? $organization->email : null,
                'phone' => array_key_exists('phone', $changed) ? $contacts->telephonesOf($organization) : null,
            ]);

            if ($details !== []) {
                $organizations[] = ['organization' => $organization->name, ...$details];
            }
        }

        $mentions = $changes->textsOfOthers($entries->modelKeys());

        if ($people === [] && $organizations === [] && $mentions === 0) {
            return PersonalDataExportDTO::nothing();
        }

        return new PersonalDataExportDTO(
            ['contacts' => $people, 'history' => $history, 'organization_details' => $organizations, 'other_texts' => $mentions],
            [
                ...array_map(fn (array $person): PersonalDataRecordDTO => $this->record('person', $person), $people),
                ...$entries->map(fn (InteractionModel $entry): PersonalDataRecordDTO => $this->record('entry', [
                    'day' => $entry->occurred_on->format('d/m/Y'),
                    'kind' => $entry->kind->label(),
                    'organization' => $entry->organization->name,
                    'body' => $this->withoutOthers($entry->body, $contacts),
                ]))->all(),
                ...array_map(fn (array $details): PersonalDataRecordDTO => $this->record('organization', $details), $organizations),
                ...($mentions === 0 ? [] : [$this->record('mentions', ['mentions' => trans_choice(self::TEXTS.'mentions', $mentions, ['count' => $mentions])])]),
            ],
        );
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $email = $subject->email();

        if ($email === null) {
            return PersonalDataErasureDTO::erased();
        }

        $erased = $this->eraser->erase($email, $subject->userId());

        if ($erased instanceof Collection) {
            // Once it is done: this also runs for a preview that is rolled back
            DB::afterCommit(fn () => $this->warnOfShared('erasure', $subject, $erased->count()));

            return PersonalDataErasureDTO::needsReview($this->monthToAnswer(), __(self::TEXTS.'shared.erasure'), $this->noteOfShared($erased->count()));
        }

        $reason = match (true) {
            $erased->doubtfulTelephones !== [] && $erased->doubtfulTexts !== [] => 'doubtful_both',
            $erased->doubtfulTelephones !== [] => 'doubtful_telephones',
            $erased->doubtfulTexts !== [] => 'doubtful_texts',
            default => null,
        };

        if ($reason !== null) {
            // Their number is known from their cards, which are gone by now: something was always erased
            return PersonalDataErasureDTO::needsReview(
                $this->monthToAnswer(),
                __(self::TEXTS.$reason),
                $erased->doubtfulTexts === [] ? null : (string) __(self::TEXTS.'doubtful_staff', ['places' => $this->eraser->placesToLookAt($erased)->describeTexts()]),
                restErased: true,
            );
        }

        // The organization, its history and its agreements stay, without anything that names the person
        return $erased->isEmpty() ? PersonalDataErasureDTO::erased() : PersonalDataErasureDTO::anonymized();
    }

    /** What the association has to answer whoever asks (art. 12.3 GDPR) */
    private function monthToAnswer(): DateTimeImmutable
    {
        return $this->timezone->today()->modify('+1 month');
    }

    /** Only for whoever answers the request: how many cards there are and where, never whose */
    private function noteOfShared(int $cards): string
    {
        return trans_choice(self::TEXTS.'shared.staff', $cards, ['count' => $cards]);
    }

    /** For whoever keeps the contacts to look into: never whose address it is */
    private function warnOfShared(string $asked, PersonalDataSubject $subject, int $people): void
    {
        Log::warning('Contacts: several contact people share the address of a personal data request, and none was handed over nor changed', [
            'asked' => $asked,
            'user_id' => $subject->userId(),
            'people' => $people,
        ]);
    }

    /**
     * @return array<string, string|null>
     */
    private function personData(PersonModel $person, ContactsOfSubject $contacts): array
    {
        return [
            'organization' => $person->organization->name,
            'name' => $person->name,
            'role' => $this->withoutOthers($person->role, $contacts),
            'email' => trim((string) $person->email),
            'phone' => $person->phone,
            'notes' => $this->withoutOthers($person->notes, $contacts),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function entryData(InteractionModel $entry, ContactsOfSubject $contacts): array
    {
        return [
            'day' => $entry->occurred_on->format('Y-m-d'),
            'kind' => $entry->kind->value,
            'organization' => $entry->organization->name,
            'body' => $this->withoutOthers($entry->body, $contacts),
        ];
    }

    /** What the team wrote about the person, without what names the other people of the contacts */
    private function withoutOthers(?string $text, ContactsOfSubject $contacts): ?string
    {
        return $text === null ? null : $contacts->ofOthers->hideIn($text, __('contacts::personal_data.somebody_else'));
    }

    /**
     * @param  array<string, mixed>  $fields  what is empty is left out
     */
    private function record(string $title, array $fields): PersonalDataRecordDTO
    {
        $labelled = [];

        foreach ($fields as $key => $value) {
            if (is_string($value) && $value !== '') {
                $labelled[(string) __(self::TEXTS."fields.{$key}")] = $value;
            }
        }

        return new PersonalDataRecordDTO(__(self::TEXTS."records.{$title}"), $labelled);
    }
}
