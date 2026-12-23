<?php

declare(strict_types=1);

namespace Modules\Contacts\Filament\Resources\AgreementResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Modules\Contacts\Filament\Resources\AgreementResource;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\AgreementModel;
use Modules\Contacts\Infrastructure\Services\ContactsWriter;

class CreateAgreement extends CreateRecord
{
    use HasKnowledgeGuideAction;

    protected static string $resource = AgreementResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $agreement = new AgreementModel($data);
        app(ContactsWriter::class)->create($agreement);

        return $agreement;
    }

    protected function getHeaderActions(): array
    {
        return [
            ...array_filter([$this->knowledgeGuideAction('contacts.panel.contacts')]),
        ];
    }

    public function getTitle(): string
    {
        return __('contacts::contacts.pages.create_agreement');
    }
}
