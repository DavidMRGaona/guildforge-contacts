<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\Contacts\Infrastructure\Mail\AgreementMailSubject;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use SensitiveParameter;

/**
 * Takes a person out of the contacts (contacts#29). Every text of the module is read, since anybody may
 * be named anywhere: there are some hundreds, written by hand.
 *
 * In the caller's transaction. Rows are looked for first, then held and looked for again: always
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
        $held = [];

        // Looked for again once held: a card may have changed meanwhile, and with it what to look for
        while (true) {
            $contacts = ContactsOfSubject::withAddress($email);

            if ($contacts->isShared()) {
                return $contacts->people;
            }

            $found = $this->changesFor($contacts);
            $wanted = $this->rowsToHold($contacts, $found);

            if (array_diff(array_merge(...array_values($wanted)), $held) === []) {
                break;
            }

            $this->hold(OrganizationModel::query(), $wanted['organizations']);
            // As whoever deletes them does, so nobody writes an entry with somebody who is going
            $this->hold(PersonModel::query(), $wanted['people'], 'for update');
            $this->hold(AgreementModel::query(), $wanted['agreements']);
            $this->hold(InteractionModel::query(), $wanted['interactions']);

            $held = array_merge($held, ...array_values($wanted));
        }

        $this->write(OrganizationModel::query(), $found->organizations);
        $this->write(PersonModel::query(), $found->people);
        $this->write(AgreementModel::query(), $found->agreements);
        $this->write(InteractionModel::query(), $found->interactions);

        // What the managers were told of an agreement said its title
        AgreementMailSubject::forget(...array_keys(array_filter($found->agreements, static fn (array $changes): bool => array_key_exists('title', $changes))));

        // Their entries lose the link with them
        PersonModel::query()->whereKey($contacts->people->modelKeys())->delete();

        return $found->organizations !== [] || $found->people !== [] || $found->agreements !== [] || $found->interactions !== [];
    }

    /**
     * @return array{organizations: list<string>, people: list<string>, agreements: list<string>, interactions: list<string>}
     */
    private function rowsToHold(ContactsOfSubject $contacts, ContactsChanges $found): array
    {
        $organizations = array_keys($found->organizations);
        $people = array_keys($found->people);

        foreach ($contacts->people as $person) {
            $organizations[] = $person->organization_id;
            $people[] = $person->id;
        }

        return [
            'organizations' => array_values(array_unique($organizations)),
            'people' => array_values(array_unique($people)),
            'agreements' => array_keys($found->agreements),
            'interactions' => array_keys($found->interactions),
        ];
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
     * @param  list<string>  $ids
     */
    private function hold(Builder $rows, array $ids, string $lock = self::HOLD): void
    {
        $rows->whereKey($ids)->orderBy('id')->lock($lock)->get(['id']);
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  array<string, array<string, string|null>>  $changes  by id
     */
    private function write(Builder $rows, array $changes): void
    {
        foreach ($changes as $id => $columns) {
            (clone $rows)->whereKey($id)->update($columns);
        }
    }
}
