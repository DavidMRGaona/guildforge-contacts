<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Contacts\Infrastructure\Mail\AgreementMailSubject;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\Privacy\ArchivedPeopleRetention;
use SensitiveParameter;
use Throwable;

/**
 * Takes a person out of the contacts (contacts#29). Every text of the module is read, since anybody may
 * be named anywhere: there are some hundreds, written by hand.
 */
final readonly class ContactsEraser
{
    private const int CHUNK = 200;

    /**
     * Whoever has an address. In the caller's transaction.
     *
     * @param  string|null  $userId  their account: what it did here is held too, for the source that
     *                               erases it later in the same transaction and could not wait its turn
     * @return Collection<int, PersonModel>|ContactsChanges the people who share the address, when nothing was
     *                                                      touched for it; otherwise what was changed
     */
    public function erase(#[SensitiveParameter] string $email, ?string $userId = null): Collection|ContactsChanges
    {
        return $this->eraseContacts(static fn (): ContactsOfSubject => ContactsOfSubject::withAddress($email), $this->workOf($userId));
    }

    /**
     * One card, and everything that names that person elsewhere. In the caller's transaction.
     */
    public function eraseCard(PersonModel $person): PlacesToLookAt
    {
        $found = $this->eraseContacts(static fn (): ContactsOfSubject => ContactsOfSubject::ofCard($person), $this->sharing($person));

        return $found instanceof ContactsChanges ? $this->placesToLookAt($found) : new PlacesToLookAt;
    }

    /** By the names of the organizations, in order, for whoever has to look there */
    public function placesToLookAt(ContactsChanges $changes): PlacesToLookAt
    {
        $names = OrganizationModel::query()
            ->whereKey([...$changes->doubtfulTelephones, ...array_keys($changes->doubtfulTexts)])
            ->orderBy('name')
            ->pluck('name', 'id');
        $texts = [];

        foreach ($names->intersectByKeys($changes->doubtfulTexts) as $id => $name) {
            // Two with the same name are said once
            $texts[$name] = array_values(array_unique([...$texts[$name] ?? [], ...$changes->doubtfulTexts[$id]]));
        }

        return new PlacesToLookAt(array_values($names->only($changes->doubtfulTelephones)->all()), $texts);
    }

    /**
     * The same for all the people of an archived organization, together or not at all (contacts#57), but for the
     * address and the telephones of the others (ContactsOfSubject::ofArchivedCard()). Only if its time is still
     * over once its rows are held: nobody has used the organization again, written a note, added a person nor
     * lengthened the period (contacts#37).
     *
     * With one of them left behind, nobody could tell what is theirs from what they shared with those already gone.
     *
     * @return list<ContactsChanges> what was changed for each who went; empty when they stay
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function eraseArchived(OrganizationModel $organization, ArchivedPeopleRetention $retention): array
    {
        $rows = new HeldRows([$organization->id]);

        foreach ($this->peopleOf($organization) as $person) {
            $rows = $rows->with($this->sharing($person));
        }

        while (true) {
            // Its own transaction, or a savepoint of the caller's: either everybody or nobody
            DB::beginTransaction();

            try {
                $rows->hold();
                $organization = OrganizationModel::query()->find($organization->id);

                if (! $organization instanceof OrganizationModel || ! $retention->isOver($organization)) {
                    DB::rollBack();

                    return [];
                }

                // Told apart once, with everybody there, and taken out with the first of them
                $ofItsPeople = $organization->details_settled ? [] : ContactsOfSubject::ofEachPersonOf($organization);
                $needed = new HeldRows;
                $changes = [];

                foreach ($this->peopleOf($organization) as $person) {
                    $contacts = ContactsOfSubject::ofArchivedCard($person, $organization, $ofItsPeople);
                    $found = $this->changesFor($contacts);
                    $needed = $needed->with($this->sharing($person))->with($this->rowsToHold($contacts, $found));

                    // With one row missing nothing else is written: the rest are only looked at, for theirs
                    if ($rows->covers($needed)) {
                        $this->write($contacts, $found);
                        $this->warnOfDoubtful($found);
                        $changes[] = $found;
                        $ofItsPeople = [];
                    }
                }

                if ($rows->covers($needed)) {
                    DB::commit();

                    return $changes;
                }

                // As in eraseContacts(): all of them again, from the start
                $rows = $rows->with($needed);
                DB::rollBack();
            } catch (Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        }
    }

    /**
     * @return Collection<int, PersonModel>
     */
    private function peopleOf(OrganizationModel $organization): Collection
    {
        return PersonModel::query()->where('organization_id', $organization->id)->orderBy('id')->get();
    }

    /** The card and whoever is left with the same address, who is marked when it goes */
    private function sharing(PersonModel $person): HeldRows
    {
        return new HeldRows(people: array_values([$person->id, ...PersonModel::query()->withAddress(ContactDetails::emailKey($person->email))->pluck('id')->all()]));
    }

    /**
     * @param  Closure(): ContactsOfSubject  $look
     * @return Collection<int, PersonModel>|ContactsChanges
     */
    private function eraseContacts(Closure $look, HeldRows $rows): Collection|ContactsChanges
    {
        while (true) {
            // A savepoint: going back to it lets go of what was held since
            DB::beginTransaction();

            try {
                $rows->hold();
                $contacts = $look();

                if ($contacts->isShared()) {
                    DB::rollBack();

                    return $contacts->people;
                }

                $found = $this->changesFor($contacts);
                $needed = $this->rowsToHold($contacts, $found);

                if ($rows->covers($needed)) {
                    $this->write($contacts, $found);
                    $this->warnOfDoubtful($found);
                    DB::commit();

                    return $found;
                }

                // Never one more on top, which would break the order: all of them again, from the start
                $rows = $rows->with($needed);
                DB::rollBack();
            } catch (Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        }
    }

    private function write(ContactsOfSubject $contacts, ContactsChanges $found): void
    {
        $this->update(OrganizationModel::query(), $found->organizations);
        $this->update(PersonModel::query(), $found->people);
        $this->update(AgreementModel::query(), $found->agreements);
        $this->update(InteractionModel::query(), $found->interactions);

        // What the managers were told of an agreement, and who muted it, say its title
        AgreementMailSubject::forget(...array_keys(array_filter($found->agreements, static fn (array $changes): bool => array_key_exists('title', $changes))));

        // Their entries lose the link with them
        $contacts->people->each(static fn (PersonModel $person): ?bool => $person->delete());
    }

    /**
     * For whoever keeps the contacts to look into, once it is done: this also runs for a preview that is rolled
     * back. Never a number, nor whose it is.
     */
    private function warnOfDoubtful(ContactsChanges $found): void
    {
        if ($found->doubtfulTelephones !== []) {
            DB::afterCommit(static fn () => Log::warning('Contacts: the telephones of some organizations may still hold one of an erased person, written next to others with nothing to tell them apart', [
                'organizations' => $found->doubtfulTelephones,
            ]));
        }

        if ($found->doubtfulTexts !== []) {
            DB::afterCommit(static fn () => Log::warning('Contacts: some texts may still hold the telephone of an erased person, written without its country, or anything else with the same digits', [
                'texts' => $found->doubtfulTexts,
            ]));
        }
    }

    private function workOf(?string $userId): HeldRows
    {
        return $userId === null ? new HeldRows : new HeldRows(
            agreements: array_values(AgreementModel::query()->where('responsible_id', $userId)->pluck('id')->all()),
            interactions: array_values(InteractionModel::query()->where('author_id', $userId)->pluck('id')->all()),
        );
    }

    private function rowsToHold(ContactsOfSubject $contacts, ContactsChanges $found): HeldRows
    {
        return new HeldRows(
            array_keys($found->organizations),
            [...array_keys($found->people), ...array_values($contacts->people->map(static fn (PersonModel $person): string => $person->id)->all())],
            array_keys($found->agreements),
            array_keys($found->interactions),
        );
    }

    public function changesFor(ContactsOfSubject $contacts): ContactsChanges
    {
        $doubtful = [];
        $texts = [];
        $look = static function (string $place, string $organizationId, AgreementModel|InteractionModel|OrganizationModel|PersonModel $row) use ($contacts, &$texts): void {
            if (! in_array($place, $texts[$organizationId] ?? [], true) && $contacts->leavesDoubtfulTextsIn($row)) {
                $texts[$organizationId][] = $place;
            }
        };

        $organizations = $this->look(OrganizationModel::query(), static function (OrganizationModel $organization) use ($contacts, $look, &$doubtful): array {
            if ($contacts->leavesDoubtfulTelephonesIn($organization)) {
                $doubtful[] = $organization->id;
            }

            $look('notes', $organization->id, $organization);

            return $contacts->changesOfOrganization($organization);
        });
        $people = $this->look(PersonModel::query(), static function (PersonModel $person) use ($contacts, $look): array {
            $look('people', $person->organization_id, $person);

            return $contacts->changesOfPerson($person);
        });
        $agreements = $this->look(AgreementModel::query(), static function (AgreementModel $agreement) use ($contacts, $look): array {
            $look('agreements', $agreement->organization_id, $agreement);

            return $contacts->changesOfAgreement($agreement);
        });
        $interactions = $this->look(InteractionModel::query(), static function (InteractionModel $interaction) use ($contacts, $look): array {
            $look('history', $interaction->organization_id, $interaction);

            return $contacts->changesOfInteraction($interaction);
        });

        return new ContactsChanges($organizations, $people, $agreements, $interactions, $doubtful, $texts);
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
     * @param  array<string, array<string, string|null>>  $changes  by id
     */
    private function update(Builder $rows, array $changes): void
    {
        foreach ($changes as $id => $columns) {
            (clone $rows)->whereKey($id)->update($columns);
        }
    }
}
