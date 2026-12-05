<?php

namespace App\Services\BloodRequests;

use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use Illuminate\Support\Carbon;

/**
 * R5.2: a request made for an unverified facility belongs to the one donation
 * that created it, so a slot that donation will not fill can never be filled by
 * anything else. Such slots are cancelled rather than left PENDING forever.
 *
 * Used when processing leaves a component unmatched, and when the creating
 * attempt ends without collecting at all (cancelled, deferred, or redirected
 * to another target).
 */
class UnverifiedRequestSettler
{
    public function __construct(
        private readonly BloodRequestStatusRecomputer $requests,
    ) {}

    /**
     * The attempt ended without a collected unit: release the request it
     * created, if it created one.
     */
    public function releaseFor(DonationAttempt $attempt, ?BsfStaffAccount $actor, string $reason): void
    {
        $request = $attempt->request_id === null ? null : BloodRequest::query()->find($attempt->request_id);

        if ($request !== null) {
            $this->cancelOpenSlots($request, $actor, $reason);
        }
    }

    public function cancelOpenSlots(BloodRequest $request, ?BsfStaffAccount $actor, string $reason, ?Carbon $occuredAt = null): void
    {
        if ($request->from_unverified_bsf_id === null) {
            return;
        }

        $occuredAt ??= now();

        $request->units()
            ->open()
            ->get()
            ->each(function (BloodRequestUnit $slot) use ($actor, $reason, $occuredAt): void {
                $slot->update([
                    'status' => RequestUnitStatus::Cancelled,
                    'updated_at' => now(),
                    'version' => $slot->version + 1,
                ]);

                $slot->timeline()->create([
                    'action' => RequestUnitAction::DonorFailed,
                    // No staff member when the system ends the attempt (a block by an app administrator).
                    'recorded_by' => $actor?->getKey(),
                    'description' => $reason,
                    'occured_at' => $occuredAt,
                ]);
            });

        $this->requests->recompute($request->refresh(), $actor);
    }
}
