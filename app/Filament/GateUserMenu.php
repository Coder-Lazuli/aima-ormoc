<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Livewire\SimpleUserMenu;

/**
 * The user menu shown on the first-login gate screens (forced password change,
 * Terms acceptance), used by the gate layout.
 *
 * Filament's menu is panel-wide, so it normally carries the profile link and
 * the role switcher. Neither belongs on a gate:
 *
 * - Profile points back at the very screen enforcing the gate, so it is a
 *   no-op that reads like a broken link.
 * - Switching role from a gate is worse than a no-op: the switcher resolves
 *   another role's dashboard, which the terms or password middleware will
 *   immediately redirect back here, so it bounces without ever explaining why.
 *
 * Only sign out is left, and it is the one action a person blocked at a gate
 * genuinely needs. The theme switcher is not an item here — Filament renders
 * it separately from the item list — so light/dark still works.
 */
class GateUserMenu extends SimpleUserMenu
{
    /**
     * @return array<int, Action>
     */
    protected function getUserMenuItems(): array
    {
        return collect(parent::getUserMenuItems())
            ->filter(fn ($item): bool => $item->getName() === 'logout')
            ->values()
            ->all();
    }
}
