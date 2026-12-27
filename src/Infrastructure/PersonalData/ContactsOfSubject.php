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

    /** Size of organizations.phone */
    private const int PHONE_LENGTH = 40;

    /**
     * @param  Collection<int, PersonModel>  $people  the cards that are theirs
     * @param  ContactDetails  $theirs  what only they have
     * @param  ContactDetails  $ofOthers  what only the other people have
     * @param  string|null  $archivedOrganizationId  the only organization whose address and telephones may
     *                                               change, when nobody asked for it: its time is over
     * @param  list<ContactDetails>  $ofItsPeople  what is taken out of them there, by person
     */
    private function __construct(
        public Collection $people,
        private ContactDetails $theirs,
        public ContactDetails $ofOthers,
        private bool $shared,
        private ?string $archivedOrganizationId = null,
        private array $ofItsPeople = [],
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
     * One card of an archived organization whose time is over (contacts#37). Nobody asked for it, so the
     * address and the telephones of every other organization stay, even when they are the same: one in use
     * would lose how to reach it, and an archived one has a time of its own. In theirs only what is of one
     * person goes, and what several have is of the organization.
     *
     * @param  list<ContactDetails>  $ofItsPeople  what ofEachPersonOf() told apart with all its people there, to take
     *                                             it out with this card; none when it is already out. With fewer of
     *                                             them left, what they shared would look like the last one's
     */
    public static function ofArchivedCard(PersonModel $person, OrganizationModel $organization, array $ofItsPeople): self
    {
        $card = self::ofCard($person);

        return new self(
            $card->people,
            $card->theirs,
            $card->ofOthers,
            false,
            $organization->id,
            $ofItsPeople,
        );
    }

    /**
     * What only each of its people has. Another card of the same person, here or elsewhere, is not somebody
     * else: the one erased last no longer comes back here for it.
     *
     * @return list<ContactDetails>
     */
    public static function ofEachPersonOf(OrganizationModel $organization): array
    {
        $everybody = PersonModel::query()->get(['id', 'organization_id', 'name', 'email', 'email_is_shared', 'phone']);

        return array_values($everybody->where('organization_id', $organization->id)->map(static function (PersonModel $person) use ($everybody): ContactDetails {
            $theirs = ContactDetails::of(null, [$person]);

            return ($person->email_is_shared ? $theirs->withoutAddresses() : $theirs)
                ->apartFrom(ContactDetails::of(null, $everybody->reject(static fn (PersonModel $other): bool => self::isTheSame($other, $person))));
        })->all());
    }

    /** The same name with two different addresses is two people */
    private static function isTheSame(PersonModel $one, PersonModel $other): bool
    {
        $addresses = array_unique(array_filter([ContactDetails::emailKey($one->email), ContactDetails::emailKey($other->email)]));

        return count($addresses) <= 1 && ContactDetails::nameKey($one->name) === ContactDetails::nameKey($other->name);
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

        if (! $this->mayChangeDetailsOf($organization)) {
            return $changes;
        }

        $email = $organization->email;

        foreach ($this->whoseDetailsGo() as $theirs) {
            $email = $theirs->hasAddress($email) ? null : $email;
        }

        $phone = $this->telephonesLeftIn($organization);

        if ($email !== $organization->email) {
            $changes['email'] = $email;
        }

        if (filled($organization->phone) && $phone !== $organization->phone) {
            $changes['phone'] = $phone;
        }

        return $changes;
    }

    /** Whether the telephones left in an organization still have digits like theirs, for somebody to look at them */
    public function leavesDoubtfulTelephonesIn(OrganizationModel $organization): bool
    {
        return $this->mayChangeDetailsOf($organization)
            && filled($organization->phone)
            && ! $this->goesWhole($organization)
            && ContactDetails::telephonesOfAll($this->whoseDetailsGo())->isDoubtfulIn($organization->phone);
    }

    private function mayChangeDetailsOf(OrganizationModel $organization): bool
    {
        return $this->archivedOrganizationId === null || $organization->id === $this->archivedOrganizationId;
    }

    /**
     * @return list<ContactDetails>
     */
    private function whoseDetailsGo(): array
    {
        return $this->archivedOrganizationId === null ? [$this->theirs] : $this->ofItsPeople;
    }

    private function telephonesLeftIn(OrganizationModel $organization): ?string
    {
        if (blank($organization->phone) || $this->goesWhole($organization)) {
            return null;
        }

        // Everybody's at once: one after another, what is left would depend on who goes first
        $left = ContactDetails::telephonesOfAll($this->whoseDetailsGo())->takeOutOf($organization->phone);

        // Written apart they may take more than before, and one that does not fit would never be erased
        return $left !== null && mb_strlen($left) > self::PHONE_LENGTH ? str_replace(' / ', '/', $left) : $left;
    }

    /** Asked for by whoever is the organization */
    private function goesWhole(OrganizationModel $organization): bool
    {
        return $this->archivedOrganizationId === null && $this->isAlone($organization);
    }

    /** Which of the telephones of an organization are theirs, of what changesOfOrganization() takes away */
    public function telephonesOf(OrganizationModel $organization): string
    {
        return $this->isAlone($organization)
            // One of somebody known elsewhere is not handed over, though it goes with the rest
            ? (string) $this->ofOthers->takeOutOfTelephones((string) $organization->phone, withDoubtful: false)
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
     * Whether what is left in the texts of a row may still be their telephone, for somebody to look at them (contacts#59).
     * Not in what goes with them: their entries, and in an archived organization those of all its people.
     */
    public function leavesDoubtfulTextsIn(AgreementModel|InteractionModel|OrganizationModel|PersonModel $row): bool
    {
        [$texts, $goes] = match (true) {
            $row instanceof OrganizationModel => [[$row->notes], false],
            $row instanceof PersonModel => [[$row->role, $row->notes], $this->people->contains('id', $row->id) || $row->organization_id === $this->archivedOrganizationId],
            $row instanceof AgreementModel => [[$row->title, $row->conditions], false],
            $row instanceof InteractionModel => [[$row->body], $row->person_id !== null && ($this->people->contains('id', $row->person_id) || $row->organization_id === $this->archivedOrganizationId)],
        };

        return ! $goes && array_any(
            array_filter($texts, filled(...)),
            fn (string $text): bool => $this->theirs->mayBeWrittenIn($text) && $this->theirs->mayBeWrittenIn($this->theirs->hideIn($text, '|')),
        );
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
