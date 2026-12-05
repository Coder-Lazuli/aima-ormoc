<?php

namespace App\Actions;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\UnverifiedRequestSettler;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Support\BloodUnitEventTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.8: the physical disposal of a unit the facility has in hand. TO_DISCARD is a conclusion, not an
 * outcome — DISCARDED is the fact that the bag was actually destroyed, and it is the true terminal state.
 *
 * A unit already awaiting discard is confirmed as it is. A unit being processed, in quarantine or in stock can be
 * discarded too, but only with a reason: there is no expiry or failed result behind it, so staff say why, and
 * only once any reservation for a transfer has been cleared (an outbound unit is cleared first, then disposed
 * of). A discarded unit leaves its request slot, which is released; a unit still being processed for an
 * unverified facility's request takes that request's open slots with it, as a donation that yields nothing does.
 *
 * R4.2.8 puts no role restriction on this, and none is applied: the honest-mistake reasoning behind the
 * backdated correction applies just as much to confirming a bag was thrown out. Custody still does — a
 * facility may only dispose of what it holds.
 */
class DiscardBloodUnitAction
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitCustody $custody,
        private readonly BloodUnitExpiry $expiry,
        private readonly UnverifiedRequestSettler $unverified,
    ) {}

    /**
     * @param  ?string  $notes  the reason, required unless the unit is already awaiting discard
     */
    public function handle(
        BloodUnit $unit,
        BsfStaffAccount $actor,
        ?string $notes = null,
        ?int $baseVersion = null,
        ?string $occurredAt = null,
    ): BloodUnit {
        return DB::transaction(function () use ($unit, $actor, $notes, $baseVersion, $occurredAt): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertHeldBy($unit, $actor);

            // Guards a unit discarded from a status the table already refuses, so the refusal names the
            // actual problem rather than surfacing as a generic "cannot accept this event".
            if (! in_array($unit->status, BloodUnitLifecycleService::discardable(), true)) {
                throw ValidationException::withMessages([
                    'status' => sprintf(
                        'A blood unit that is %s cannot be discarded.',
                        $unit->status->getLabel(),
                    ),
                ]);
            }

            $awaiting = $unit->status === BloodUnitStatus::ToDiscard;

            // Set aside for a transfer, the unit is on its way out: the reservation is cleared first.
            if (! $awaiting && $unit->destination_bsf_id !== null && $unit->request_unit_id === null) {
                throw ValidationException::withMessages([
                    'status' => 'This unit is reserved for a transfer. Release it from its batch before discarding it.',
                ]);
            }
            $reason = filled($notes) ? trim((string) $notes) : null;

            if (! $awaiting && $reason === null) {
                throw ValidationException::withMessages([
                    'notes' => 'Give the reason for discarding this unit.',
                ]);
            }

            if ($reason !== null && mb_strlen($reason) > 2000) {
                throw ValidationException::withMessages(['notes' => 'The reason can be at most 2000 characters.']);
            }

            // Now, or the time staff state: never in the future, never before the unit's previous event.
            $at = BloodUnitEventTime::resolve($unit, $occurredAt !== null ? Carbon::parse($occurredAt) : null, now());

            // A unit that is gone can no longer fill its request slot or go where it was set aside for.
            $this->expiry->releaseLinkedSlot($unit, 'The linked blood unit was discarded.', $at);

            // A unit being processed for an unverified facility's request: that request is exclusive to the
            // donation, so with the donation gone its open slots can never be filled (as when nothing is yielded).
            if ($unit->status === BloodUnitStatus::Processing && $unit->request_id !== null) {
                $request = BloodRequest::query()->whereKey($unit->request_id)->first();

                if ($request?->from_unverified_bsf_id !== null) {
                    $this->unverified->cancelOpenSlots($request, $actor, 'The donation that created this request was discarded.', $at);
                }
            }

            // R4.2.10: a unit still in a batch (one not yet taken out by what made it unusable) leaves it with the reservation.
            $batchId = $unit->refresh()->batch_id;

            $discarded = $this->lifecycle->record(
                $unit,
                BloodUnitAction::Discarded,
                $actor,
                attributes: $batchId === null ? [] : ['batch_id' => null],
                description: $awaiting
                    ? 'Physical disposal confirmed.'
                    : sprintf('Physical disposal recorded; discarded while %s.', mb_strtolower($unit->status->getLabel())),
                notes: $reason,
                occuredAt: $at,
                batchId: $batchId,
            );

            if ($batchId !== null) {
                app(BatchMembership::class)->unitLeft($batchId, $actor);
            }

            return $discarded;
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
