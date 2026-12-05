<?php

namespace App\Actions;

use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\DonorAccount;
use Illuminate\Validation\ValidationException;

/**
 * R2.4 — the donor's opt-in to live location sharing. Consent is the presence of a `consented_livetracking_donor_accs`
 * row, so granting it twice is the same consent. Only an active donor account can opt in. The donor panel and the donor
 * API both call this. Like a location update, a grant is not audited; the withdrawal is
 * (`WithdrawLiveTrackingConsentAction`).
 *
 * @throws ValidationException
 */
class GrantLiveTrackingConsentAction
{
    public function handle(DonorAccount $account): ConsentedLivetrackingDonorAcc
    {
        if (! $account->isActive()) {
            throw ValidationException::withMessages([
                'consent' => 'Donor access is not active, so location sharing cannot be turned on.',
            ]);
        }

        return $account->liveTrackingConsent()->firstOrCreate([], ['consented_at' => now()]);
    }
}
