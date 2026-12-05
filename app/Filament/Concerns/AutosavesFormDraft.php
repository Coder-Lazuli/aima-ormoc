<?php

namespace App\Filament\Concerns;

use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Livewire\Attributes\Renderless;

/**
 * R8.4: a single-page create form (a Filament create page) keeps its draft without a Next: the browser calls `keepDraft()` after 15
 * seconds and then every 30 while the form has changed (resources/views/filament/forms/draft-autosave.blade.php). The page lists what it keeps
 * (KeepsFormDraft) and gets the restore, Discard draft and the deletion once the record is created from here.
 */
trait AutosavesFormDraft
{
    use KeepsFormDraft;

    protected function fillForm(): void
    {
        $this->callHook('beforeFill');

        $this->restoreDraft([]);

        $this->callHook('afterFill');
    }

    /** Kept without checking the form: a half-filled form is what a draft is for. */
    #[Renderless]
    public function keepDraft(): void
    {
        $this->saveDraft();
    }

    protected function afterCreate(): void
    {
        $this->forgetDraft();
    }

    protected function getHeaderActions(): array
    {
        return [$this->discardDraftAction()];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.forms.draft-autosave'),
            $this->getFormContentComponent(),
        ]);
    }
}
