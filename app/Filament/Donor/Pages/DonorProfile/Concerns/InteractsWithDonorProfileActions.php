<?php

namespace App\Filament\Donor\Pages\DonorProfile\Concerns;

use Filament\Actions\Action;

/**
 * Makes donor account schema actions addressable by name on the Livewire
 * component, mirroring InteractsWithContactActions.
 *
 * The consent and deactivation rows render as schema rows (not a table), and
 * Filament only routes an action by its bare name when it is registered on
 * the component. Account uses this alongside the contact action registry.
 */
trait InteractsWithDonorProfileActions
{
    public function cacheInteractsWithDonorProfileActions(): void
    {
        foreach ($this->getDonorProfileActions() as $action) {
            if (! $action->isHidden()) {
                $this->cacheAction($action);
            }
        }
    }

    /**
     * @return array<string, Action>
     */
    protected function getDonorProfileActions(): array
    {
        $actions = [];

        if (method_exists($this, 'consent') && $this->consent() !== null) {
            $actions['withdraw-live-tracking-consent'] = $this->withdrawConsentAction();
        }

        if (method_exists($this, 'deactivateAction')) {
            $actions['deactivate-donor-access'] = $this->deactivateAction();
        }

        return $actions;
    }
}
