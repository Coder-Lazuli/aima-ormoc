<?php

namespace App\Actions;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.7: the receiver confirms custody, and a unit that left the system
 * re-entering through any verified BSF.
 *
 * TRANSFERRED_OUT_OF_SYS is not terminal - the unit may come back later through
 * a completely different verified facility (verified blood bank -> unverified
 * station -> verified blood station), so the receiving facility is passed in
 * rather than derived from the original reservation.
 */
class ReceiveTransferredUnitAction
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitCustody $custody,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestStatusRecomputer $requests,
    ) {}

    public function handle(
        BloodUnit $unit,
        BsfVerified $receivingBsf,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
        ?int $currentVolumeMl = null,
        ?string $notes = null,
        bool $nonReactiveConfirmed = false,
    ): BloodUnit {
        $notes = $notes === null ? null : trim($notes);

        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'The note may not be longer than 2000 characters.']);
        }

        return DB::transaction(function () use ($unit, $receivingBsf, $actor, $baseVersion, $currentVolumeMl, $notes, $nonReactiveConfirmed): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertReceivingAt($actor, $receivingBsf);

            $reEntering = $unit->status === BloodUnitStatus::TransferredOutOfSystem;

            // The volume can only have gone down while the unit was away, so
            // a return may restate it but never above what it was.
            if ($currentVolumeMl !== null && ($currentVolumeMl < 0 || $currentVolumeMl > (int) $unit->current_approx_volume_ml)) {
                throw ValidationException::withMessages([
                    'current_approx_volume_ml' => "The volume cannot be more than the {$unit->current_approx_volume_ml} mL it was when it left.",
                ]);
            }

            // R4.2.7: a unit in transit is confirmed by the facility it was sent
            // to. Re-entry from outside the system is the one case open to any
            // verified facility.
            if (! $reEntering && (int) $unit->destination_bsf_id !== (int) $receivingBsf->bsf_id) {
                throw new AuthorizationException('Only the facility this unit was sent to can confirm its receipt.');
            }

            // R4.2.9: a unit that left before its screening was recorded (it was quarantined) has none on record, so
            // the receiving staff attest that the donation tested non-reactive, as for any outside unit.
            $needsScreening = $reEntering && $unit->final_screened_at === null;

            if ($needsScreening && ! $nonReactiveConfirmed) {
                throw ValidationException::withMessages([
                    'non_reactive_confirmed' => 'This unit left before its screening was recorded, so the non-reactive screening attestation must be confirmed before it can come back.',
                ]);
            }

            $actor->loadMissing('user');

            // R4.2.7: re-entry checks expiration automatically - a pure date
            // comparison, no staff judgment. Cold-chain integrity during the
            // untracked period stays a separate, notes-based discard decision.
            $expired = $unit->expiration !== null && now()->greaterThan($unit->expiration);

            $batchId = $unit->batch_id;

            $unit = $this->lifecycle->record(
                $unit,
                BloodUnitAction::Stored,
                $actor,
                // The destination is reached, so the unit is no longer reserved
                // for it; left set it would count as reserved at its own
                // facility forever (R4.2.2's "genuinely available").
                attributes: [
                    'kept_by_verified_bsf' => $receivingBsf->getKey(),
                    // R4.2.10: the unit has arrived, so it is out of its batch.
                    'batch_id' => null,
                    ...($currentVolumeMl !== null ? ['current_approx_volume_ml' => $currentVolumeMl] : []),
                    ...($needsScreening ? [
                        'malaria' => false,
                        'syphilis_tpha' => false,
                        'hbsag' => false,
                        'hiv_ag_ab' => false,
                        'anti_hcv' => false,
                        'final_screened_by' => $actor->user?->getFilamentName(),
                        'final_screened_at' => now(),
                    ] : []),
                ],
                description: match (true) {
                    $expired && $reEntering => 'Re-entered the system past its expiration; held for discard.',
                    $expired => 'Received past its expiration; held for discard.',
                    $reEntering && $needsScreening => 'Re-entered the system through a verified facility. Non-reactive screening attested.',
                    $reEntering => 'Re-entered the system through a verified facility.',
                    default => 'Receipt confirmed by the receiving facility.',
                },
                notes: $notes === '' ? null : $notes,
                statusOverride: $expired ? BloodUnitStatus::ToDiscard : null,
                batchId: $batchId,
            );

            if ($batchId !== null) {
                app(BatchMembership::class)->unitLeft($batchId, null);
            }

            if ($unit->request_unit_id === null) {
                return $unit;
            }

            // R5.2-EX11: a unit that left the system and came back either
            // reverts its slot to READY_FOR_PICKUP, or - when it came back
            // past its expiration and is now held for discard - has its slot
            // closed, since there is no longer any unit that could satisfy it.
            if ($expired) {
                $slotRow = $unit->requestUnit()->lockForUpdate()->firstOrFail();

                $slot = $this->matcher->revertSlot(
                    $slotRow,
                    $unit,
                    // R5.2: an unverified-facility request cancels, a standard one reopens.
                    $slotRow->request->from_unverified_bsf_id !== null
                        ? RequestUnitAction::DonorFailed
                        : RequestUnitAction::UnitRejected,
                    $actor,
                    'The blood unit returned from the unverified facility past its expiration and is held for discard.',
                );

                $this->requests->recompute($slot->request, $actor);

                return $unit;
            }

            // A slot's transit/arrival is the requesting facility's business;
            // the handling facility learns it through its own inventory.
            $slot = $this->matcher->advanceAfterScreening($unit, $actor);

            if ($slot !== null) {
                $this->requests->recompute($slot->request, $actor);
            }

            return $unit;
        }, 3);
    }

    private function assertVersion(BloodUnit $unit, ?int $baseVersion): void
    {
        if ($baseVersion !== null && (int) $baseVersion !== (int) $unit->version) {
            throw ValidationException::withMessages([
                'version' => 'This record was modified by another user. Please refresh and try again.',
            ]);
        }
    }
}
