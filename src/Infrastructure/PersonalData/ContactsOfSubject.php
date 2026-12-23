<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use Illuminate\Database\Eloquent\Collection;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use SensitiveParameter;

/**
 * What the contacts hold of whoever has an address (contacts#29): the cards with it, and what has to
 * change everywhere else for nothing to name them. Built once per request for their data, from what is
 * stored at that moment.
 */
final readonly class ContactsOfSubject
{
    /** Size of agreements.title and people.role */
    private const int SHORT_TEXT_LENGTH = 255;

    /**
     * @param  Collection<int, PersonModel>  $people  the cards with the address
     * @param  ContactDetails  $theirs  what only they have
     * @param  ContactDetails  $ofOthers  what only the other people have
     */
    private function __construct(
        private string $email,
        public Collection $people,
        private ContactDetails $theirs,
        public ContactDetails $ofOthers,
    ) {}

    public static function withAddress(#[SensitiveParameter] string $email): self
    {
        $people = PersonModel::query()
            ->with('organization')
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->orderBy('id')
            ->get();
        $theirs = ContactDetails::of($email, $people);
        $ofOthers = ContactDetails::of(null, PersonModel::query()->whereNotIn('id', $people->modelKeys())->get(['id', 'name', 'email', 'phone']));

        return new self($email, $people, $theirs->apartFrom($ofOthers), $ofOthers->apartFrom($theirs));
    }

    /**
     * Several people with different names share the address (a shop's, a town hall's), and nobody can
     * tell which one is asking. The same name in two organizations is one person.
     */
    public function isShared(): bool
    {
        return $this->people
            ->map(static fn (PersonModel $person): string => ContactDetails::nameKey($person->name))
            ->unique()
            ->count() > 1;
    }

    /**
     * @return array<string, string|null> column => what it has to hold
     */
    public function changesOfOrganization(OrganizationModel $organization): array
    {
        $changes = $this->textChanges(['notes' => $organization->notes]);
        $hasTheirAddress = $this->isAddressOf($organization);

        if ($hasTheirAddress) {
            $changes['email'] = null;
        }

        // With nobody else to answer there, the organization is that person
        if (filled($organization->phone) && ($this->theirs->hasPhone($organization->phone) || ($hasTheirAddress && $organization->people()->doesntExist()))) {
            $changes['phone'] = null;
        }

        return $changes;
    }

    /**
     * @return array<string, string|null>
     */
    public function changesOfAgreement(AgreementModel $agreement): array
    {
        return $this->textChanges(['title' => $agreement->title, 'conditions' => $agreement->conditions]);
    }

    /**
     * @return array<string, string|null>
     */
    public function changesOfInteraction(InteractionModel $interaction): array
    {
        return $this->people->contains('id', $interaction->person_id)
            ? ($interaction->body === '' ? [] : ['body' => ''])
            : $this->textChanges(['body' => $interaction->body]);
    }

    /**
     * Of somebody else's card.
     *
     * @return array<string, string|null>
     */
    public function changesOfPerson(PersonModel $person): array
    {
        return $this->people->contains('id', $person->id)
            ? []
            : $this->textChanges(['role' => $person->role, 'notes' => $person->notes]);
    }

    private function isAddressOf(OrganizationModel $organization): bool
    {
        return ContactDetails::emailKey($organization->email) === $this->email;
    }

    /**
     * @param  array<string, string|null>  $texts
     * @return array<string, string>
     */
    private function textChanges(array $texts): array
    {
        $changes = [];

        foreach ($texts as $column => $text) {
            if ($text === null || $text === '') {
                continue;
            }

            $without = $this->theirs->hideIn($text, __('contacts::personal_data.removed'));

            if ($without !== $text) {
                $changes[$column] = in_array($column, ['title', 'role'], true) ? mb_substr($without, 0, self::SHORT_TEXT_LENGTH) : $without;
            }
        }

        return $changes;
    }
}
