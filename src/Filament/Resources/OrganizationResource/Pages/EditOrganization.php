<?php

declare(strict_types=1);

namespace Modules\Contacts\Filament\Resources\OrganizationResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Contacts\Filament\Actions\ContactActions;
use Modules\Contacts\Filament\Concerns\RefusesStaleForms;
use Modules\Contacts\Filament\Resources\OrganizationResource;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;

class EditOrganization extends EditRecord
{
    use HasKnowledgeGuideAction;
    use RefusesStaleForms;

    protected static string $resource = OrganizationResource::class;

    public function getTitle(): string
    {
        return __('contacts::contacts.pages.edit_organization');
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    protected function afterFill(): void
    {
        $record = $this->getRecord();

        if ($record instanceof OrganizationModel) {
            $this->rememberWhatIsRead($record);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ($record instanceof OrganizationModel) {
            $this->saveUnchanged($record, $data);
            // The page stays open. Read again: a day comes back from the database written otherwise
            $this->rememberWhatIsRead($record->refresh());
        }

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [
            ContactActions::archive(),
            ContactActions::unarchive(),
            ContactActions::deleteOrganization(),
            ...array_filter([$this->knowledgeGuideAction('contacts.panel.contacts')]),
        ];
    }
}
