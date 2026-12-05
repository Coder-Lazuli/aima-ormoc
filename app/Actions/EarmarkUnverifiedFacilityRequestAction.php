<?php

namespace App\Actions;

use App\Enums\BloodUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.2: staff earmark existing STORED stock directly toward an unverified
 * facility's paper request.
 *
 * The second of the two creation paths v13 names, and it is deliberately a
 * separate action from EarmarkRequestUnitAction rather than a mode of it: this
 * one *creates* the request and its single slot and links the unit to it, all
 * in one transaction, so the paper request is satisfied by stock the facility
 * already holds instead of by a donation. The ordinary earmark action now
 * refuses an unverified request outright (R5.2's exclusivity), which is what
 * keeps the two paths from bleeding into each other.
 *
 * Exactly one slot, always: the unit's own component, because this path exists
 * to send the unit the facility picked, not to open a need and wait. The
 * donation path is the one that may carry a multi-slot paper request, because
 * only there is there a second donation that could fill the remainder.
 *
 * The unit's STORED status and the holder-only rule are re-checked here rather
 * than assumed, since this action mints the slot they apply to.
 */
class EarmarkUnverifiedFacilityRequestAction
{
    public function __construct(
        private readonly CreateBloodRequestAction $createRequest,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestVisibility $visibility,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the paper request; must carry
     *                                      `from_unverified_bsf_id`, the patient
     *                                      fields, and a `slots` list which this
     *                                      action requires to be exactly one entry
     *                                      matching the unit's own component.
     */
    public function handle(
        array $data,
        string $unitSerial,
        BsfVerified $handlingBsf,
        BsfStaffAccount $actor,
        ?string $notes = null,
    ): BloodRequest {
        // R4.2.8: an expired unit is settled and refused before it can take a slot.
        $candidate = BloodUnit::query()->whereKey(trim($unitSerial))->first();

        if ($candidate !== null) {
            $this->expiry->assertUsable($candidate);
        }

        return DB::transaction(function () use ($data, $unitSerial, $handlingBsf, $actor, $notes): BloodRequest {
            if (! $this->visibility->actsOnRequests($actor)) {
                throw new AuthorizationException('Only active staff of an active verified facility can earmark a blood unit to an unverified facility\'s request.');
            }

            $unit = BloodUnit::query()
                ->whereKey(trim($unitSerial))
                ->lockForUpdate()
                ->first();

            if ($unit === null) {
                throw ValidationException::withMessages([
                    'unit_serial' => 'No blood unit with that serial number exists.',
                ]);
            }

            if ((int) $unit->kept_by_verified_bsf !== (int) $handlingBsf->getKey()) {
                throw new AuthorizationException(
                    'A facility can only link a blood unit it currently holds.'
                );
            }

            if ($unit->status !== BloodUnitStatus::Stored) {
                throw ValidationException::withMessages([
                    'blood_unit_id' => 'Only a stored blood unit can be earmarked to an unverified facility\'s request.',
                ]);
            }

            $this->assertSingleSlotMatchesUnit($data, $unit);

            $request = $this->createRequest->handle(
                $data,
                $actor,
                (int) $data['from_unverified_bsf_id'],
            );

            $slot = $request->units()->sole();

            // R5.2: the unit is already screened - it is STORED - so the link
            // resolves to READY_FOR_PICKUP through the shared derivation rather
            // than sitting at SCREENING_UNIT awaiting a result that will never
            // be recorded against it.
            $slot = $this->matcher->earmarkStoredUnit($slot, $unit, $handlingBsf, $actor, filled($notes) ? trim($notes) : null);

            $this->requests->recompute($request, $actor);

            return $request->refresh();
        });
    }

    /**
     * The one slot this path creates has to be for the component the chosen
     * unit actually is, since nothing else will ever be able to fill a
     * mismatched slot on an unverified request (R5.2) - it could only ever be
     * cancelled.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertSingleSlotMatchesUnit(array $data, BloodUnit $unit): void
    {
        $slots = $data['slots'] ?? null;

        if (! is_array($slots) || count($slots) !== 1 || (int) ($slots[0]['quantity'] ?? 0) !== 1) {
            throw ValidationException::withMessages([
                'slots' => 'Earmarking stock for an unverified facility creates one request for the single unit you selected.',
            ]);
        }

        if ((string) $slots[0]['component'] !== (string) $unit->component) {
            throw ValidationException::withMessages([
                'slots' => sprintf(
                    'The selected blood unit is %s, so that is the only component this request can ask for.',
                    $unit->component,
                ),
            ]);
        }
    }
}
