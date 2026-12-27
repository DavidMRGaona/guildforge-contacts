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
     *
     * @return list<string> the names of the organizations whose telephones somebody has to look at
     */
    public function eraseCard(PersonModel $person): array
    {
        $found = $this->eraseContacts(static fn (): ContactsOfSubject => ContactsOfSubject::ofCard($person), $this->sharing($person));

        return $found instanceof ContactsChanges
            ? array_values(OrganizationModel::query()->whereKey($found->doubtfulTelephones)->orderBy('name')->pluck('name')->map(strval(...))->all())
            : [];
    }

    /**
     * The same for a card of an archived organization, but for the address and the telephones of the others
     * (ContactsOfSubject::ofArchivedCard()), and only if its time is still over once its rows are
     * held: nobody has used the organization again, written a note, added a person nor lengthened the period
     * (contacts#37).
     *
     * @return ContactsChanges|null what was changed; null when the card stays
     *
     * @throws RetentionPolicyUnavailableException
     */
    public function eraseArchivedCard(PersonModel $person, ArchivedPeopleRetention $retention): ?ContactsChanges
    {
        // All its people: what is theirs in the organization is told apart with everybody there
        $people = PersonModel::query()->where('organization_id', $person->organization_id)->pluck('id')->all();
        $rows = $this->sharing($person)->with(new HeldRows([$person->organization_id], [$person->id, ...array_values($people)]));

        return DB::transaction(function () use ($person, $retention, $rows): ?ContactsChanges {
            $goes = false;

            $found = $this->eraseContacts(static function () use ($person, $retention, &$goes): ?ContactsOfSubject {
                $organization = OrganizationModel::query()->find($person->organization_id);
                $contacts = $organization instanceof OrganizationModel && $retention->isOver($organization)
                    ? ContactsOfSubject::ofArchivedCard($person, $organization)
                    : null;
                $goes = $contacts?->people->isNotEmpty() ?? false;

                return $contacts;
            }, $rows);

            if (! $goes || ! $found instanceof ContactsChanges) {
                return null;
            }

            // With the card or not at all: whoever goes later, tonight or another night, leaves them alone
            OrganizationModel::query()->whereKey($person->organization_id)->toBase()->update(['details_settled' => true]);

            return $found;
        });
    }

    /** Whoever is left with the same address is marked when the card goes */
    private function sharing(PersonModel $person): HeldRows
    {
        return new HeldRows(people: array_values(PersonModel::query()->withAddress(ContactDetails::emailKey($person->email))->pluck('id')->all()));
    }

    /**
     * @param  Closure(): (ContactsOfSubject|null)  $look  null when there is nothing to erase after all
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

                if (! $contacts instanceof ContactsOfSubject) {
                    DB::rollBack();

                    return new ContactsChanges([], [], [], []);
                }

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

        return new ContactsChanges(
            $this->look(OrganizationModel::query(), static function (OrganizationModel $organization) use ($contacts, &$doubtful): array {
                if ($contacts->leavesDoubtfulTelephonesIn($organization)) {
                    $doubtful[] = $organization->id;
                }

                return $contacts->changesOfOrganization($organization);
            }),
            $this->look(PersonModel::query(), $contacts->changesOfPerson(...)),
            $this->look(AgreementModel::query(), $contacts->changesOfAgreement(...)),
            $this->look(InteractionModel::query(), $contacts->changesOfInteraction(...)),
            $doubtful,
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
     * @param  array<string, array<string, string|null>>  $changes  by id
     */
    private function update(Builder $rows, array $changes): void
    {
        foreach ($changes as $id => $columns) {
            (clone $rows)->whereKey($id)->update($columns);
        }
    }
}
