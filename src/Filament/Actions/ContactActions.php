<?php

declare(strict_types=1);

namespace Modules\Contacts\Filament\Actions;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Modules\Contacts\Application\Services\OrganizationArchiveServiceInterface;
use Modules\Contacts\Domain\Enums\OrganizationStatus;
use Modules\Contacts\Filament\Support\ArchivedPeopleTexts;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\PersonalData\PlacesToLookAt;
use Modules\Contacts\Infrastructure\Services\ContactsWriter;

/**
 * The actions of the organization page and list, built once so the row menu and the page header
 * stay identical. Deleting always asks twice: the dialog and a ticked box saying what is lost.
 */
final class ContactActions
{
    public static function archive(): Action
    {
        return Action::make('archive')
            ->label(__('contacts::contacts.actions.archive'))
            ->icon('heroicon-o-archive-box')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(__('contacts::contacts.actions.archive_heading'))
            ->modalDescription(fn (OrganizationModel $record, ArchivedPeopleTexts $texts): string => $texts->onArchiving($record))
            ->authorize('archive')
            ->visible(fn (OrganizationModel $record): bool => $record->status === OrganizationStatus::Active)
            ->action(function (OrganizationModel $record, OrganizationArchiveServiceInterface $service): void {
                $service->archive($record);

                Notification::make()->title(__('contacts::contacts.actions.archived'))->success()->send();
            });
    }

    public static function unarchive(): Action
    {
        return Action::make('unarchive')
            ->label(__('contacts::contacts.actions.unarchive'))
            ->icon('heroicon-o-archive-box-arrow-down')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(__('contacts::contacts.actions.unarchive_heading'))
            ->modalDescription(__('contacts::contacts.actions.unarchive_description'))
            ->authorize('unarchive')
            ->visible(fn (OrganizationModel $record): bool => $record->status === OrganizationStatus::Archived)
            ->action(function (OrganizationModel $record, OrganizationArchiveServiceInterface $service): void {
                $service->unarchive($record);

                Notification::make()->title(__('contacts::contacts.actions.unarchived'))->success()->send();
            });
    }

    public static function deleteOrganization(): DeleteAction
    {
        return self::withSecondConfirmation(
            DeleteAction::make(),
            'organization',
        );
    }

    public static function deletePerson(): DeleteAction
    {
        return self::withSecondConfirmation(
            DeleteAction::make()
                ->using(static function (PersonModel $record, array $data, ContactsWriter $writer): bool {
                    self::askToLookAt($writer->deletePerson($record, (bool) ($data['everywhere'] ?? false)));

                    return true;
                }),
            'person',
            Checkbox::make('everywhere')
                ->label(__('contacts::contacts.delete.person_everywhere'))
                ->helperText(__('contacts::contacts.delete.person_everywhere_hint')),
        );
    }

    /** They stay until they are closed: nothing says it again */
    private static function askToLookAt(PlacesToLookAt $places): void
    {
        $said = array_filter([
            'person_doubtful' => $places->telephones === [] ? null : ['organizations' => implode(', ', $places->telephones)],
            'person_doubtful_texts' => $places->texts === [] ? null : ['places' => $places->describeTexts()],
        ]);

        foreach ($said as $key => $where) {
            Notification::make()
                ->title(__("contacts::contacts.delete.{$key}_title"))
                ->body(e(__("contacts::contacts.delete.{$key}_body", $where)))
                ->warning()
                ->persistent()
                ->send();
        }
    }

    public static function deleteAgreement(): DeleteAction
    {
        return self::withSecondConfirmation(
            DeleteAction::make(),
            'agreement',
        );
    }

    /**
     * @param  'organization'|'person'|'agreement'  $subject
     */
    private static function withSecondConfirmation(DeleteAction $action, string $subject, Checkbox ...$before): DeleteAction
    {
        return $action
            ->requiresConfirmation()
            ->modalHeading(__('contacts::contacts.delete.'.$subject.'_heading'))
            ->modalDescription(__('contacts::contacts.delete.'.$subject.'_description'))
            ->schema([
                ...$before,
                Checkbox::make('confirmation')
                    ->label(__('contacts::contacts.delete.'.$subject.'_check'))
                    ->accepted()
                    ->required(),
            ]);
    }
}
