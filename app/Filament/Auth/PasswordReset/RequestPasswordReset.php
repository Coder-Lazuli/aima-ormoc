<?php

namespace App\Filament\Auth\PasswordReset;

use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;

/**
 * R1.9 — the "Forgot password?" entry of the admin and facility sign-in pages.
 *
 * A reset is now an emailed or texted link (R1.17), requested from one public
 * page for every panel (`account-link.request`), so this panel page only
 * forwards there. It stays registered because Filament shows the sign-in page's
 * "Forgot password?" link only while a password-reset page is configured.
 */
class RequestPasswordReset extends BaseRequestPasswordReset
{
    public function mount(): void
    {
        // The panel travels with the request so the page can offer a way back to this panel's sign-in.
        $this->redirect(route('account-link.request', ['panel' => filament()->getId()]));
    }
}
