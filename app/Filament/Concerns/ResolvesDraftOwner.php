<?php

namespace App\Filament\Concerns;

use App\Models\User;
use Filament\Facades\Filament;

/**
 * R8.4: whose draft it is and where they were working, for KeepsFormDraft and KeepsActionDraft.
 */
trait ResolvesDraftOwner
{
    /**
     * The facility the person is working at, so a person at two facilities has a draft at each; the app administrator's panel
     * has none, and its drafts are its own.
     */
    protected function draftScope(): string
    {
        if (Filament::getCurrentPanel()?->getId() === 'admin') {
            return 'admin';
        }

        return 'bsf:'.(int) Filament::auth()->user()?->bsfStaffAccount?->bsf_verified_id;
    }

    protected function draftUser(): ?User
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user : null;
    }
}
