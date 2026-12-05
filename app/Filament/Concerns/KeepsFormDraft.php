<?php

namespace App\Filament\Concerns;

use App\Services\Drafts\FormDrafts;
use App\Support\When;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Icons\Heroicon;

/**
 * R8.4: a multi-step create form keeps what has been entered each time Next passes a step, for the person filling it in. Opening
 * the form again fills it in (step 1 first, every step with what was kept), and each step is checked again when Next is pressed.
 * The entry is gone once the form is submitted or discarded, and after seven days (FormDrafts).
 *
 * A form lists the fields it keeps (`draftFields()`), not the ones it leaves out: a field added to the form later is not kept
 * until someone decides it may be. Typed details of a person who is not on record, consents, times that default to "now",
 * uploads and typed confirmations are never listed.
 *
 * The page keeps its own `$data` (the form's state path) and calls `restoreDraft()` from `mount()` in place of `form->fill()`,
 * `saveDraft()` from each step's `afterValidation` (`savingDraft()` adds that to a step), `forgetDraft()` once its submit has
 * succeeded, and lists `discardDraftAction()` among its header actions.
 */
trait KeepsFormDraft
{
    use ResolvesDraftOwner;

    /** The form's name in the drafts, e.g. `create-batch`. */
    abstract protected function draftForm(): string;

    /**
     * The form's fields that may be kept.
     *
     * @return list<string>
     */
    abstract protected function draftFields(): array;

    /**
     * Fills the form from its starting values, then from the draft where there is one. The page's `cleanDraft()` then drops what
     * is no longer valid, and says so.
     *
     * @param  array<string, mixed>  $defaults
     */
    protected function restoreDraft(array $defaults): void
    {
        $draft = $this->draftUser() === null ? null : app(FormDrafts::class)->find($this->draftUser(), $this->draftScope(), $this->draftForm());

        // A form with no starting values of its own to give starts on its fields' own defaults.
        if ($defaults === []) {
            $this->form->fill();

            if ($draft === null) {
                return;
            }

            $defaults = (array) $this->data;
        }

        $this->form->fill([...$defaults, ...($draft?->data ?? [])]);

        if ($draft === null) {
            return;
        }

        $dropped = $this->cleanDraft();

        Notification::make()
            ->title('Your unfinished entry was restored')
            ->body(trim('Last saved '.When::moment($draft->updated_at).'. Each step is checked again when you press Next. Use Discard draft to start over. '.$dropped))
            ->status($dropped === null ? 'info' : 'warning')
            ->send();
    }

    /**
     * What the draft held that can no longer be used (a request that closed, a unit that left stock) is taken out of `$this->data`;
     * returns what to tell the person, or null when nothing was taken out.
     */
    protected function cleanDraft(): ?string
    {
        return null;
    }

    /** Keeps the form as it stands: called when a step has passed its checks. */
    protected function saveDraft(): void
    {
        if ($this->draftUser() === null) {
            return;
        }

        app(FormDrafts::class)->save($this->draftUser(), $this->draftScope(), $this->draftForm(), (array) $this->data, $this->draftFields());
    }

    /** Adds the keeping to a step that has no `afterValidation` of its own. */
    protected function savingDraft(Step $step): Step
    {
        return $step->afterValidation(fn () => $this->saveDraft());
    }

    /** Once the form's submit has succeeded. */
    protected function forgetDraft(): void
    {
        if ($this->draftUser() !== null) {
            app(FormDrafts::class)->discard($this->draftUser(), $this->draftScope(), $this->draftForm());
        }
    }

    protected function hasDraft(): bool
    {
        return $this->draftUser() !== null
            && app(FormDrafts::class)->find($this->draftUser(), $this->draftScope(), $this->draftForm()) !== null;
    }

    /** Offered only while there is a draft to discard; the page is opened again blank. */
    protected function discardDraftAction(): Action
    {
        return Action::make('discardDraft')
            ->label('Discard draft')
            ->icon(Heroicon::OutlinedTrash)
            ->color('gray')
            ->link()
            ->visible(fn (): bool => $this->hasDraft())
            ->requiresConfirmation()
            ->modalHeading('Discard your unfinished entry?')
            ->modalDescription('What you entered on the steps you passed is deleted, and the form starts again.')
            ->modalSubmitActionLabel('Discard')
            // A redirect rides on the answer to this click, so the blank form is there at once; a script run after it waited for the modal.
            ->action(function (): void {
                $this->forgetDraft();

                $this->redirect(static::getUrl());
            });
    }
}
