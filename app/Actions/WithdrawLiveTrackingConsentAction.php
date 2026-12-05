<?php

namespace App\Actions;

use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R2.4 — self-service withdrawal of live location tracking consent.
 *
 * Consent is the presence of a `consented_livetracking_donor_accs` row, so
 * withdrawing is a hard delete of that row (the per-barangay location rows
 * cascade with it). A donor may only withdraw consent on their own account,
 * and the event is recorded as `LIVE_TRACKING_CONSENT_WITHDRAWN`.
 *
 * Withdrawing also clears the donor's hourly note (`ReportLiveLocationAction::noteKey`), so the next consent starts with
 * no limit and its first report is stored (owner, 2026-11-16, B144).
 *
 * @throws ValidationException
 */
class WithdrawLiveTrackingConsentAction
{
    public function handle(DonorAccount $account, ?User $actor = null): void
    {
        DB::transaction(function () use ($account, $actor): void {
            $actor ??= auth()->user();

            if ($actor?->id !== $account->user_id) {
                throw ValidationException::withMessages([
                    'consent' => 'You can only withdraw live tracking consent on your own donor account.',
                ]);
            }

            /** @var ConsentedLivetrackingDonorAcc|null $consent */
            $consent = ConsentedLivetrackingDonorAcc::query()
                ->where('donor_acc_id', $account->id)
                ->lockForUpdate()
                ->first();

            if ($consent === null) {
                throw ValidationException::withMessages([
                    'consent' => 'Live location tracking consent is not currently active.',
                ]);
            }

            $consentedAt = $consent->consented_at;

            $consent->delete();

            app(AuditService::class)->record(
                code: 'LIVE_TRACKING_CONSENT_WITHDRAWN',
                subjectType: 'users',
                subjectId: $account->user_id,
                description: 'Withdrew live location tracking consent',
                details: [
                    'donor_account_id' => $account->id,
                    'consented_at' => $consentedAt?->toISOString(),
                ],
                actor: $actor,
            );
        });

        // After the withdrawal has committed: a note cleared for a withdrawal that rolled back would only allow an earlier refresh.
        Cache::forget(ReportLiveLocationAction::noteKey((string) $account->getKey()));
    }
}
