<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;

/**
 * The rows of the contacts an erasure is going to write, held all at once and always in the same order:
 * organizations, people, agreements and history, each by id, and the links after them (contacts#29).
 * The organizations of every row come first, since deleting one takes it and then all that hangs from
 * it, so neither waits for the other half way.
 */
final readonly class HeldRows
{
    /** Whoever adds an agreement holds a key share of the organization: they need not wait. Whoever adds a note or a person does */
    private const string HOLD = 'for no key update';

    /**
     * @param  list<string>  $organizations
     * @param  list<string>  $people
     * @param  list<string>  $agreements
     * @param  list<string>  $interactions
     */
    public function __construct(
        public array $organizations = [],
        public array $people = [],
        public array $agreements = [],
        public array $interactions = [],
    ) {}

    public function with(self $more): self
    {
        return new self(
            $this->join($this->organizations, $more->organizations),
            $this->join($this->people, $more->people),
            $this->join($this->agreements, $more->agreements),
            $this->join($this->interactions, $more->interactions),
        );
    }

    public function covers(self $needed): bool
    {
        return $this->with($needed)->count() === $this->count();
    }

    /** In the caller's transaction, until it ends */
    public function hold(): void
    {
        $organizations = $this->join($this->organizations, [
            ...$this->organizationsOf(PersonModel::query(), $this->people),
            ...$this->organizationsOf(AgreementModel::query(), $this->agreements),
            ...$this->organizationsOf(InteractionModel::query(), $this->interactions),
        ]);

        $this->lock(OrganizationModel::query(), $organizations);
        // As whoever deletes them does, so nobody writes an entry with somebody who is going
        $this->lock(PersonModel::query(), $this->people, 'for update');
        $this->lock(AgreementModel::query(), $this->agreements);
        $this->lock(InteractionModel::query(), $this->interactions);
    }

    private function count(): int
    {
        return count($this->organizations) + count($this->people) + count($this->agreements) + count($this->interactions);
    }

    /**
     * @param  list<string>  $ids
     * @param  list<string>  $more
     * @return list<string>
     */
    private function join(array $ids, array $more): array
    {
        return array_values(array_unique([...$ids, ...$more]));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function organizationsOf(Builder $rows, array $ids): array
    {
        return $ids === [] ? [] : array_values($rows->whereKey($ids)->distinct()->pluck('organization_id')->map(strval(...))->all());
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  list<string>  $ids
     */
    private function lock(Builder $rows, array $ids, string $lock = self::HOLD): void
    {
        if ($ids !== []) {
            $rows->whereKey($ids)->orderBy('id')->lock($lock)->get(['id']);
        }
    }
}
