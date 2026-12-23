<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use SensitiveParameter;

/**
 * Takes a person out of the contacts (contacts#29). Every text of the module is read, since anybody may
 * be named anywhere: there are some hundreds, written by hand.
 *
 * In the caller's transaction. Rows are looked for first, then held and looked at again: always
 * organizations, people, agreements and history, each by id, as deleting an organization does.
 */
final readonly class ContactsEraser
{
    private const int CHUNK = 200;

    /** Whoever adds an entry or an agreement holds a key share of the organization: they need not wait */
    private const string HOLD = 'for no key update';

    /**
     * @return Collection<int, PersonModel>|bool the people who share the address, when nothing was
     *                                           touched for it; otherwise whether anything was changed
     */
    public function erase(#[SensitiveParameter] string $email): Collection|bool
    {
        $contacts = ContactsOfSubject::withAddress($email);

        if ($contacts->isShared()) {
            return $contacts->people;
        }

        $found = $this->changesFor($contacts);
        $peopleIds = [...$contacts->people->modelKeys(), ...array_keys($found->people)];

        $organizations = $this->hold(OrganizationModel::query(), [
            ...array_keys($found->organizations),
            ...$contacts->people->map(static fn (PersonModel $person): string => $person->organization_id)->all(),
        ]);
        // Held as whoever deletes them does, so nobody writes an entry with somebody who is going
        $people = $this->hold(PersonModel::query(), $peopleIds, 'for update');

        // Somebody may have changed a card meanwhile
        $contacts = ContactsOfSubject::withAddress($email);

        if ($contacts->isShared()) {
            return $contacts->people;
        }

        $changed = $this->write($organizations, $contacts->changesOfOrganization(...)) !== [];
        $changed = $this->write($people, $contacts->changesOfPerson(...)) !== [] || $changed;
        $agreements = $this->write($this->hold(AgreementModel::query(), array_keys($found->agreements)), $contacts->changesOfAgreement(...));
        $entries = $this->write(
            $this->hold(InteractionModel::query(), [
                ...array_keys($found->interactions),
                ...InteractionModel::query()->whereIn('person_id', $contacts->people->modelKeys())->pluck('id')->all(),
            ]),
            $contacts->changesOfInteraction(...),
        );

        // What the managers were told of an agreement said its title
        AgreementModel::forgetNotices(array_keys(array_filter($agreements, static fn (array $changes): bool => array_key_exists('title', $changes))));

        // Their entries lose the link with them
        PersonModel::query()->whereKey($contacts->people->modelKeys())->delete();

        return $changed || $agreements !== [] || $entries !== [];
    }

    public function changesFor(ContactsOfSubject $contacts): ContactsChanges
    {
        return new ContactsChanges(
            $this->look(OrganizationModel::query(), $contacts->changesOfOrganization(...)),
            $this->look(PersonModel::query(), $contacts->changesOfPerson(...)),
            $this->look(AgreementModel::query(), $contacts->changesOfAgreement(...)),
            $this->look(InteractionModel::query(), $contacts->changesOfInteraction(...)),
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  Closure(TModel): array<string, string|null>  $changesOf
     * @return array<string, array<string, string|null>>
     */
    private function look(Builder $rows, Closure $changesOf): array
    {
        $found = [];

        foreach ($rows->lazyById(self::CHUNK) as $row) {
            $changes = $changesOf($row);

            if ($changes !== []) {
                $found[(string) $row->getKey()] = $changes;
            }
        }

        return $found;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  array<int, mixed>  $ids
     * @return Collection<int, TModel>
     */
    private function hold(Builder $rows, array $ids, string $lock = self::HOLD): Collection
    {
        return $rows->whereKey(array_values(array_unique($ids)))->orderBy('id')->lock($lock)->get();
    }

    /**
     * @template TModel of Model
     *
     * @param  Collection<int, TModel>  $rows
     * @param  Closure(TModel): array<string, string|null>  $changesOf
     * @return array<string, array<string, string|null>> what was written
     */
    private function write(Collection $rows, Closure $changesOf): array
    {
        $written = [];

        foreach ($rows as $row) {
            $changes = $changesOf($row);

            if ($changes !== []) {
                $row->forceFill($changes)->saveQuietly();
                $written[(string) $row->getKey()] = $changes;
            }
        }

        return $written;
    }
}
