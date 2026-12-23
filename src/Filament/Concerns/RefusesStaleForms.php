<?php

declare(strict_types=1);

namespace Modules\Contacts\Filament\Concerns;

use Closure;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Contacts\Domain\Exceptions\ChangedMeanwhileException;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\InteractionModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\Services\ContactsWriter;

/**
 * Forms that never undo what happened while they were open, an erasure above all (contacts#29): opening
 * one keeps the fingerprint of its record, which is compared with the held row when it is saved.
 *
 * @phpstan-require-extends Component
 */
trait RefusesStaleForms
{
    /** Fingerprint of the record the open form shows. The browser cannot change it */
    #[Locked]
    public string $read = '';

    protected function rememberWhatIsRead(AgreementModel|InteractionModel|OrganizationModel|PersonModel $record): void
    {
        $this->read = $record->fingerprint();
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws Halt the form stays open with what was written
     */
    protected function saveUnchanged(AgreementModel|InteractionModel|OrganizationModel|PersonModel $record, array $data): void
    {
        $this->orSayItChanged(function () use ($record, $data): void {
            // A page stays open after saving
            $this->read = app(ContactsWriter::class)->update($record, $data, $this->read);
        });
    }

    /**
     * @param  Closure(): void  $save
     *
     * @throws Halt
     */
    protected function orSayItChanged(Closure $save): void
    {
        try {
            $save();
        } catch (ChangedMeanwhileException) {
            $this->sayItChanged();

            throw new Halt;
        }
    }

    protected function sayItChanged(): void
    {
        Notification::make()
            ->title(__('contacts::contacts.changed.title'))
            ->body(__('contacts::contacts.changed.body'))
            ->danger()
            ->persistent()
            ->send();
    }
}
