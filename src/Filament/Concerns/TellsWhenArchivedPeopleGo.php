<?php

declare(strict_types=1);

namespace Modules\Contacts\Filament\Concerns;

use Livewire\Attributes\On;
use Modules\Contacts\Filament\Support\ArchivedPeopleTexts;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;

/** Under the title of an archived organization's page: when its people are erased (contacts#37) */
trait TellsWhenArchivedPeopleGo
{
    public function getSubheading(): ?string
    {
        $record = $this->getRecord();

        return $record instanceof OrganizationModel ? app(ArchivedPeopleTexts::class)->onPage($record) : null;
    }

    /** The tabs are components of their own: drawing the page again is enough */
    #[On(ArchivedPeopleTexts::CHANGED)]
    public function tellWhenArchivedPeopleGoAgain(): void {}
}
