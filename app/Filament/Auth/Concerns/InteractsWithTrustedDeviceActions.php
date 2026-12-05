<?php

namespace App\Filament\Auth\Concerns;

use App\Models\UserTrustedDevice;
use Filament\Actions\Action;

/**
 * Makes the per-device "Revoke" actions of the Account Settings page
 * addressable by name on the Livewire component (R1.13).
 *
 * Mirrors InteractsWithContactActions: the trusted-device rows are rendered as
 * schema rows (not a table), and Filament can only route an action by its bare
 * name when that action is registered on the Livewire component. This trait
 * rides Filament's own cacheTraitActions() boot hook to register every visible
 * action under its name, so a row's button and Livewire tests can both mount it
 * with callAction(). Actions that are hidden are skipped, so attempting to call
 * one throws ActionNotResolvableException, exactly like any other hidden action.
 */
trait InteractsWithTrustedDeviceActions
{
    /**
     * @var array<string, Action> | null
     */
    protected ?array $memoizedTrustedDeviceActions = null;

    public function cacheInteractsWithTrustedDeviceActions(): void
    {
        foreach ($this->getTrustedDeviceActions() as $action) {
            if (! $action->isHidden()) {
                $this->cacheAction($action);
            }
        }
    }

    /**
     * @return array<string, Action>
     */
    protected function getTrustedDeviceActions(): array
    {
        return $this->memoizedTrustedDeviceActions ??= $this->buildTrustedDeviceActions();
    }

    /**
     * @return array<string, Action>
     */
    private function buildTrustedDeviceActions(): array
    {
        return $this->getTrustedDevices()
            ->mapWithKeys(fn (UserTrustedDevice $device): array => [
                "revoke-device-{$device->getKey()}" => $this->getRevokeDeviceAction($device),
            ])
            ->all();
    }
}
