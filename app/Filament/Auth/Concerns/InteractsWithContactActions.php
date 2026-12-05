<?php

namespace App\Filament\Auth\Concerns;

use App\Models\Contact;
use Filament\Actions\Action;

/**
 * Makes the per-contact "Remove" actions of the Account Settings page
 * addressable by name on the Livewire component.
 *
 * The contacts render as a single TextEntry (not a table), so their per-contact
 * actions are not attached to any schema component. Filament can only route an
 * action by its bare name when that action is registered on the Livewire
 * component. This trait rides Filament's own cacheTraitActions() boot hook (the
 * same mechanism used for header and form actions) to register every visible
 * action under its name, so Livewire tests can invoke them with callAction().
 * Actions that are hidden — the last verified contact may never be removed — are
 * skipped, so attempting to call one throws ActionNotResolvableException,
 * exactly like any other hidden action.
 */
trait InteractsWithContactActions
{
    /**
     * @var array<string, Action> | null
     */
    protected ?array $memoizedContactActions = null;

    public function cacheInteractsWithContactActions(): void
    {
        foreach ($this->getContactActions() as $action) {
            if (! $action->isHidden()) {
                $this->cacheAction($action);
            }
        }
    }

    /**
     * @return array<string, Action>
     */
    protected function getContactActions(): array
    {
        return $this->memoizedContactActions ??= $this->buildContactActions();
    }

    /**
     * @return array<string, Action>
     */
    private function buildContactActions(): array
    {
        return [
            ...$this->getContacts()
                ->sortByDesc('created_at')
                ->mapWithKeys(fn (Contact $contact): array => [
                    "remove-contact-{$contact->getKey()}" => $this->getRemoveContactAction($contact),
                    "toggle-notify-{$contact->getKey()}" => $this->getToggleNotifyAction($contact),
                ])
                ->all(),
            ...$this->extraContactActions(),
        ];
    }

    /**
     * Actions a page adds beside the per-contact ones, keyed by name. None by default; the donor Account page adds
     * Add a contact and Verify (R1.23).
     *
     * @return array<string, Action>
     */
    protected function extraContactActions(): array
    {
        return [];
    }

    /**
     * Drop the memoized actions so a toggle rebuilds them on the next render,
     * with the contact's new state in the label.
     */
    protected function forgetMemoizedContactActions(): void
    {
        $this->memoizedContactActions = null;
    }
}
