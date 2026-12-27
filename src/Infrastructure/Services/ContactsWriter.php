<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Services;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Domain\Exceptions\ChangedMeanwhileException;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\LinkModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\PersonalData\ContactDetails;
use Modules\Contacts\Infrastructure\PersonalData\ContactsEraser;

/**
 * Saves what the panel's forms write without bringing back what an erasure took away while they were
 * open (contacts#29). It holds the same rows as the erasure and in its order: the account, then the
 * organization, then the person, then the record.
 */
final readonly class ContactsWriter
{
    /** Columns that name an account of the team */
    private const array ACCOUNT_COLUMNS = ['author_id', 'responsible_id', 'created_by'];

    public function __construct(private ContactsEraser $eraser) {}

    /**
     * @throws ChangedMeanwhileException when the person or the organization of a new record is gone
     */
    public function create(AgreementModel|InteractionModel|LinkModel|PersonModel $record): void
    {
        DB::transaction(function () use ($record): void {
            $this->leaveOutErased($record);
            $record->save();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  string  $read  fingerprint() of the record when its form was opened
     * @return string that of what was saved, read before anybody else can change it
     *
     * @throws ChangedMeanwhileException
     */
    public function update(AgreementModel|InteractionModel|OrganizationModel|PersonModel $record, array $data, string $read): string
    {
        return DB::transaction(function () use ($record, $data, $read): string {
            $record->fill($data);
            $this->leaveOutErased($record);

            if ($record instanceof PersonModel) {
                $this->holdWithWhoeverSharesTheAddress($record);
            }

            $stored = $record->newQuery()->whereKey($record->getKey())->lock('for no key update')->first();

            if ($stored === null || ! hash_equals($stored->fingerprint(), $read)) {
                throw ChangedMeanwhileException::since($record->id);
            }

            $record->save();

            // As the database gives it: a day comes back written otherwise
            return $record->newQuery()->whereKey($record->getKey())->firstOrFail()->fingerprint();
        });
    }

    /**
     * @param  bool  $everywhere  also from the history with them and from every text that names them
     * @return list<string> the names of the organizations whose telephones somebody has to look at
     */
    public function deletePerson(PersonModel $person, bool $everywhere): array
    {
        return DB::transaction(function () use ($person, $everywhere): array {
            if ($everywhere) {
                return $this->eraser->eraseCard($person);
            }

            $this->holdWithWhoeverSharesTheAddress($person);
            $person->delete();

            return [];
        });
    }

    /** Those left with the address may be marked: held by id with this one, as an erasure does */
    private function holdWithWhoeverSharesTheAddress(PersonModel $person): void
    {
        $sharing = PersonModel::query()->withAddress(ContactDetails::emailKey($person->getOriginal('email')))->pluck('id');

        PersonModel::query()->whereKey([$person->id, ...$sharing])->orderBy('id')->lock('for no key update')->get(['id']);
    }

    private function leaveOutErased(Model $record): void
    {
        foreach (self::ACCOUNT_COLUMNS as $column) {
            $userId = $record->getAttribute($column);

            // One being anonymized is waited for. Deactivated ones may come back: they stay
            if ($record->isDirty($column) && $userId !== null && UserModel::query()->withTrashed()->whereKey($userId)->whereNull('anonymized_at')->sharedLock()->first(['id']) === null) {
                $record->setAttribute($column, null);
            }
        }

        // They put off the erasure of an archived organization's people and write so in it: held as the erasure
        // does, so each waits for the other, and two at once too
        if ((($record instanceof InteractionModel && $record->isDirty('occurred_on')) || ($record instanceof PersonModel && ! $record->exists))
            && OrganizationModel::query()->whereKey($record->organization_id)->lock('for no key update')->first(['id']) === null) {
            throw ChangedMeanwhileException::since($record->organization_id);
        }

        if ($record instanceof InteractionModel && $record->isDirty('person_id') && $record->person_id !== null
            && PersonModel::query()->whereKey($record->person_id)->sharedLock()->first(['id']) === null) {
            throw ChangedMeanwhileException::since($record->person_id);
        }
    }
}
