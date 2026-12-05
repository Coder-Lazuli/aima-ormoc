<?php

namespace App\Filament\Concerns;

use App\Services\Drafts\FormDrafts;
use App\Support\When;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * R8.4: the slide-over of an action on a page keeps what has been entered, for the person filling it in: when Next passes a step
 * and when the slide-over is closed. It is for measurements taken during a visit, which go stale within it, so it is kept 24
 * hours (FormDrafts::CLINICAL_HOURS) and goes the moment the record it belongs to moves on.
 *
 * What is kept is what the page lists (`actionDraftFields()`), and nothing of a draft that equals the form's starting values.
 * The page names the draft after the record and the stage the form was opened for (`actionDraftKey()`), which is null once the
 * record has moved on, so a form that was submitted, or whose record somebody else advanced, keeps nothing when it closes.
 *
 * The page calls `restoreActionDraft()` where the form is filled when the action opens, `saveActionDraft()` from the first
 * step's `afterValidation`, and lists `discardActionDraftAction()` among the action's extra footer actions; closing the
 * slide-over is caught here.
 */
trait KeepsActionDraft
{
    use ResolvesDraftOwner;

    /**
     * The names of the page's actions whose slide-over keeps a draft.
     *
     * @return list<string>
     */
    abstract protected function actionsKeepingDrafts(): array;

    /**
     * The draft's name for this action, or null when it keeps none or the record has moved on.
     *
     * @param  array<string, mixed>  $state  the form as it stands (the starting values when the action opens)
     */
    abstract protected function actionDraftKey(string $action, array $state): ?string;

    /**
     * The form's fields that may be kept.
     *
     * @param  array<string, mixed>  $state
     * @return list<string>
     */
    abstract protected function actionDraftFields(string $action, array $state): array;

    /**
     * The values the form starts with: a form that still holds them has nothing to keep.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    abstract protected function actionDraftDefaults(string $action, array $state): array;

    /**
     * What a draft held that the form would no longer take (a person who cannot be chosen now, a value the target has since
     * fixed) is taken out.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function cleanActionDraft(string $action, array $draft, array $state): array
    {
        return $draft;
    }

    /**
     * The draft to fill the form with, after the starting values, and a notice that it was restored.
     *
     * @param  array<string, mixed>  $state  the starting values
     * @return array<string, mixed>
     */
    protected function restoreActionDraft(string $action, array $state): array
    {
        $key = $this->draftUser() === null ? null : $this->actionDraftKey($action, $state);
        $draft = $key === null ? null : app(FormDrafts::class)->find($this->draftUser(), $this->draftScope(), $key);

        if ($draft === null) {
            return [];
        }

        Notification::make()
            ->info()
            ->title('Your unfinished entry was restored')
            ->body('Last saved '.When::moment($draft->updated_at).'. Check it is still right before you record it.')
            ->send();

        return $this->cleanActionDraft($action, $draft->data, $state);
    }

    /** Keeps the mounted action's form as it stands, or clears the draft when it holds nothing but the starting values. */
    protected function saveActionDraft(string $action): void
    {
        $state = (array) $this->getMountedActionSchema()?->getRawState();
        $key = $this->draftUser() === null ? null : $this->actionDraftKey($action, $state);

        if ($key === null) {
            return;
        }

        $keep = $this->actionDraftFields($action, $state);
        $entered = $this->comparable($state, $keep);

        if ($entered === $this->comparable($this->actionDraftDefaults($action, $state), $keep)) {
            app(FormDrafts::class)->discard($this->draftUser(), $this->draftScope(), $key);

            return;
        }

        app(FormDrafts::class)->save($this->draftUser(), $this->draftScope(), $key, $state, $keep, FormDrafts::CLINICAL_HOURS);
    }

    protected function hasActionDraft(string $action, array $state): bool
    {
        $key = $this->draftUser() === null ? null : $this->actionDraftKey($action, $state);

        return $key !== null && app(FormDrafts::class)->find($this->draftUser(), $this->draftScope(), $key) !== null;
    }

    /** The slide-over was closed, by Cancel, Escape or a click outside it: what was entered is kept. */
    public function unmountAction(bool|string|null $cancelParentActions = null): void
    {
        try {
            $mounted = $this->getMountedAction();
        } catch (\Throwable) {
            $mounted = null;
        }

        if ($mounted !== null && in_array($mounted->getName(), $this->actionsKeepingDrafts(), true)) {
            $this->saveActionDraft($mounted->getName());
        }

        parent::unmountAction($cancelParentActions);
    }

    /**
     * Offered in the footer only while there is a draft; it closes the slide-over, which opens blank the next time.
     *
     * @param  \Closure(): array<string, mixed>  $state  the starting values of the record as it stands
     */
    protected function discardActionDraftAction(string $action, \Closure $state): Action
    {
        return Action::make('discardActionDraft')
            ->label('Discard draft')
            ->icon(Heroicon::OutlinedTrash)
            ->color('gray')
            ->cancelParentActions()
            ->visible(fn (): bool => $this->hasActionDraft($action, $state()))
            ->action(function () use ($action, $state): void {
                $key = $this->draftUser() === null ? null : $this->actionDraftKey($action, $state());

                if ($key !== null) {
                    app(FormDrafts::class)->discard($this->draftUser(), $this->draftScope(), $key);
                }
            });
    }

    /**
     * The kept fields as strings, in one order, so 3 and "3" and null and "" read the same.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keep
     * @return array<string, string>
     */
    private function comparable(array $values, array $keep): array
    {
        $out = [];

        foreach ($keep as $field) {
            $value = $values[$field] ?? null;
            $out[$field] = is_scalar($value) ? (string) $value : json_encode($value);
        }

        ksort($out);

        return $out;
    }
}
