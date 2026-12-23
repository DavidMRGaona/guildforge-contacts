<?php

declare(strict_types=1);

namespace Modules\Contacts\Filament\Resources\AgreementResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Contacts\Filament\Actions\ContactActions;
use Modules\Contacts\Filament\Concerns\RefusesStaleForms;
use Modules\Contacts\Filament\Resources\AgreementResource;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;

class EditAgreement extends EditRecord
{
    use HasKnowledgeGuideAction;
    use RefusesStaleForms;

    protected static string $resource = AgreementResource::class;

    public function getTitle(): string
    {
        return __('contacts::contacts.pages.edit_agreement');
    }

    /**
     * Never moves the agreement to another organization, whatever the submitted state says.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['organization_id']);

        return $data;
    }

    protected function afterFill(): void
    {
        $record = $this->getRecord();

        if ($record instanceof AgreementModel) {
            $this->rememberWhatIsRead($record);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ($record instanceof AgreementModel) {
            $this->saveUnchanged($record, $data);
            // The page stays open. Read again: a day comes back from the database written otherwise
            $this->rememberWhatIsRead($record->refresh());
        }

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [
            ContactActions::deleteAgreement(),
            ...array_filter([$this->knowledgeGuideAction('contacts.panel.contacts')]),
        ];
    }
}
