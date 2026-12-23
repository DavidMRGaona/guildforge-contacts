<?php

declare(strict_types=1);

namespace Modules\Contacts\Filament\Concerns;

use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Components\Attributes\Exposed;
use Livewire\Attributes\Locked;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;

/**
 * The same for the edit dialogs of a tab (contacts#29).
 *
 * @phpstan-require-extends RelationManager
 */
trait RefusesStaleDialogs
{
    use RefusesStaleForms;

    /** The record of the edit dialog that is open */
    #[Locked]
    public ?string $readId = null;

    protected function editAction(): EditAction
    {
        return EditAction::make()
            ->beforeFormFilled(function (AgreementModel|InteractionModel|PersonModel $record): void {
                $this->rememberWhatIsRead($record);
                $this->readId = $record->id;
            })
            ->using(fn (AgreementModel|InteractionModel|PersonModel $record, array $data) => $this->saveUnchanged($record, $data));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $context
     */
    #[Exposed]
    public function mountAction(string $name, array $arguments = [], array $context = []): mixed
    {
        // What the previous dialog read says nothing about this one
        $this->read = '';
        $this->readId = null;

        return parent::mountAction($name, $arguments, $context);
    }

    /**
     * Filament closes without a word the dialog of a record that is gone, or that may not be edited any
     * more: an entry emptied by an erasure. Say so.
     *
     * @param  array<string, mixed>  $arguments
     */
    #[Exposed]
    public function callMountedAction(array $arguments = []): mixed
    {
        if ($this->readId !== null && ! $this->mayStillEdit($this->readId)) {
            $this->readId = null;
            $this->sayItChanged();
            $this->unmountAction();

            return null;
        }

        return parent::callMountedAction($arguments);
    }

    private function mayStillEdit(string $id): bool
    {
        $record = $this->getRelationship()->getModel()->newQuery()->find($id);

        return $record !== null && (auth()->user()?->can('update', $record) ?? false);
    }
}
