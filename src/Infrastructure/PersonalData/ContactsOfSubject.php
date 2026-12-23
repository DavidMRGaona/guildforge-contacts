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
     * @param  Collection<int, PersonModel>  $people  the cards that are theirs
     * @param  ContactDetails  $theirs  what only they have
     * @param  ContactDetails  $ofOthers  what only the other people have
     */
    private function __construct(
        public Collection $people,
        private ContactDetails $theirs,
        public ContactDetails $ofOthers,
        private bool $shared,
    ) {}

    public static function withAddress(#[SensitiveParameter] string $email): self
    {
        $people = PersonModel::query()->with('organization')->withAddress($email)->orderBy('id')->get();
        // Several people answer it (a shop's, a town hall's), and nobody can tell which one is asking. The
        // same name in two organizations is one person
        $shared = $people->contains('email_is_shared', true) || $people
            ->map(static fn (PersonModel $person): string => ContactDetails::nameKey($person->name))
            ->unique()
            ->count() > 1;

        return self::apart($people, ContactDetails::of($email, $people), $shared);
    }

    /** One card, chosen by whoever keeps the contacts. An address others have too is not only theirs */
    public static function ofCard(PersonModel $person): self
    {
        $people = PersonModel::query()->with('organization')->whereKey($person->id)->get();
        $theirs = ContactDetails::of(null, $people);

        return self::apart($people, $people->contains('email_is_shared', true) ? $theirs->withoutAddresses() : $theirs, false);
    }

    /**
     * @param  Collection<int, PersonModel>  $people
     */
    private static function apart(Collection $people, ContactDetails $theirs, bool $shared): self
    {
        $ofOthers = ContactDetails::of(null, PersonModel::query()->whereNotIn('id', $people->modelKeys())->get(['id', 'name', 'email', 'phone']));

        return new self($people, $theirs->apartFrom($ofOthers), $ofOthers->apartFrom($theirs), $shared);
    }

    /** Whether several people use the address, so nothing may be handed over nor erased for it */
    public function isShared(): bool
    {
        return $this->shared;
    }

    /**
     * @return array<string, string|null> column => what it has to hold
     */
    public function changesOfOrganization(OrganizationModel $organization): array
    {
        $changes = $this->textChanges(['notes' => $organization->notes]);

        if ($this->theirs->hasAddress($organization->email)) {
            $changes['email'] = null;
        }

        if (filled($organization->phone)) {
            $phone = $this->isAlone($organization) ? null : $this->theirs->takeOutOfTelephones($organization->phone);

            if ($phone !== $organization->phone) {
                $changes['phone'] = $phone;
            }
        }

        return $changes;
    }

    /** Which of the telephones of an organization are theirs, of what changesOfOrganization() takes away */
    public function telephonesOf(OrganizationModel $organization): string
    {
        return $this->isAlone($organization)
            // One of somebody known elsewhere is not handed over, though it goes with the rest
            ? (string) $this->ofOthers->takeOutOfTelephones((string) $organization->phone)
            : $this->theirs->telephonesIn((string) $organization->phone);
    }

    /** With nobody else there, the organization is that person */
    private function isAlone(OrganizationModel $organization): bool
    {
        return $this->theirs->hasAddress($organization->email)
            && $organization->people()->whereNotIn('id', $this->people->modelKeys())->doesntExist();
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
