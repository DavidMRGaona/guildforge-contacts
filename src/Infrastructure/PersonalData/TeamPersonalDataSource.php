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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\LinkModel;

/**
 * What an account did in the contacts (contacts#29): the entries it wrote, the agreements it looks
 * after and the records it linked. The copy says when and of what kind, never the text nor with whom:
 * that is about other people. Erasing takes the account away and leaves the rest as it was.
 */
final readonly class TeamPersonalDataSource implements PersonalDataSourceInterface
{
    private const string TEXTS = 'contacts::personal_data.team.';

    public function __construct(private TimezoneServiceInterface $timezone) {}

    public function key(): string
    {
        return 'contacts.team';
    }

    public function label(): string
    {
        return __(self::TEXTS.'label');
    }

    public function describe(): array
    {
        return [
            new PersonalDataCategoryDTO(
                __(self::TEXTS.'category.label'),
                __(self::TEXTS.'category.purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
        ];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();

        if ($userId === null) {
            return PersonalDataExportDTO::nothing();
        }

        $entries = InteractionModel::query()->where('author_id', $userId)->orderBy('occurred_on')->orderBy('id')->get();
        $agreements = AgreementModel::query()->where('responsible_id', $userId)->orderBy('created_at')->orderBy('id')->get();
        $links = LinkModel::query()->where('created_by', $userId)->orderBy('created_at')->orderBy('id')->get();

        if ($entries->isEmpty() && $agreements->isEmpty() && $links->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        return new PersonalDataExportDTO(
            [
                'written_entries' => $entries->map(fn (InteractionModel $entry): array => [
                    'day' => $entry->occurred_on->format('Y-m-d'),
                    'kind' => $entry->kind->value,
                    'written_at' => $this->timezone->iso($entry->created_at),
                ])->all(),
                'agreements_looked_after' => $agreements->map(static fn (AgreementModel $agreement): array => [
                    'kind' => $agreement->kind->value,
                    'status' => $agreement->status->value,
                    'review_on' => $agreement->review_on?->format('Y-m-d'),
                ])->all(),
                'linked_records' => $links->map(fn (LinkModel $link): array => [
                    'linked_at' => $this->timezone->iso($link->created_at),
                ])->all(),
            ],
            [
                ...$entries->map(fn (InteractionModel $entry): PersonalDataRecordDTO => $this->record('entry', [
                    'day' => $entry->occurred_on->format('d/m/Y'),
                    'kind' => $entry->kind->label(),
                    'written_at' => $entry->created_at === null ? '' : $this->timezone->format($entry->created_at),
                ]))->all(),
                ...$agreements->map(fn (AgreementModel $agreement): PersonalDataRecordDTO => $this->record('agreement', [
                    'kind' => $agreement->kind->label(),
                    'status' => $agreement->status->label(),
                    'review_on' => $agreement->review_on?->format('d/m/Y') ?? '',
                ]))->all(),
                ...$links->map(fn (LinkModel $link): PersonalDataRecordDTO => $this->record('link', [
                    'linked_at' => $link->created_at === null ? '' : $this->timezone->format($link->created_at),
                ]))->all(),
            ],
        );
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $userId = $subject->userId();

        if ($userId === null) {
            return PersonalDataErasureDTO::erased();
        }

        $changed = $this->forget(AgreementModel::query(), 'responsible_id', $userId)
            + $this->forget(InteractionModel::query(), 'author_id', $userId)
            + $this->forget(LinkModel::query(), 'created_by', $userId);

        return $changed > 0 ? PersonalDataErasureDTO::anonymized() : PersonalDataErasureDTO::erased();
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     */
    private function forget(Builder $rows, string $column, string $userId): int
    {
        // Held by id first, so two erasures at once take them in the same order
        $ids = (clone $rows)->where($column, $userId)->orderBy('id')->lock('for no key update')->pluck('id');

        return $rows->whereKey($ids->all())->update([$column => null]);
    }

    /**
     * @param  array<string, string>  $fields  what is empty is left out
     */
    private function record(string $title, array $fields): PersonalDataRecordDTO
    {
        $labelled = [];

        foreach (array_filter($fields, static fn (string $value): bool => $value !== '') as $key => $value) {
            $labelled[(string) __(self::TEXTS."fields.{$key}")] = $value;
        }

        return new PersonalDataRecordDTO(__(self::TEXTS."records.{$title}"), $labelled);
    }
}
