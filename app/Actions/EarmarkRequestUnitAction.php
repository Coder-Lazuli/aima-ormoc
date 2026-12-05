<?php

namespace App\Actions;

use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\IncomingReservationNotifier;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R5.2: staff earmark an existing STORED unit to an open slot.
 *
 * The one manual link in the system — every other slot link is a consequence of
 * something that happened to a unit (R4.2.1's collection decision, R4.2.2's
 * component match). This one is a staff judgment, which is why it is a distinct
 * action rather than another caller of the matcher.
 *
 * The unit may come from the acting facility's own stock (self-fulfilment) or,
 * once transferred to it, from anywhere — "any facility" in v13 describes where
 * the unit came from, not who may link it. The two hard limits are the ones the
 * matcher already enforces: the unit must be STORED, and the acting facility
 * must currently hold it. A slot can never hold a unit the handling facility
 * does not have.
 *
 * Linking never requires a crossmatch (R4.2.5); the pass is only needed later,
 * at issuance (R4.2.6).
 */
class EarmarkRequestUnitAction
{
    public function __construct(
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestVisibility $visibility,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly BloodUnitExpiry $expiry,
        private readonly IncomingReservationNotifier $incomingReservations,
    ) {}

    public function handle(
        BloodRequestUnit $slot,
        string $unitSerial,
        BsfVerified $handlingBsf,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
        ?string $notes = null,
        ?string $batchId = null,
    ): BloodRequestUnit {
        $validated = Validator::make(['unit_serial' => $unitSerial, 'notes' => $notes], [
            'unit_serial' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        // R4.2.8: an expired unit is settled and refused before it can take a slot.
        $candidate = BloodUnit::query()->whereKey(trim($validated['unit_serial']))->first();

        if ($candidate !== null) {
            $this->expiry->assertUsable($candidate);
        }

        return DB::transaction(function () use ($slot, $validated, $handlingBsf, $actor, $baseVersion, $batchId): BloodRequestUnit {
            $note = filled($validated['notes'] ?? null) ? trim($validated['notes']) : null;

            $slot = BloodRequestUnit::query()
                ->whereKey($slot->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($slot, $baseVersion);

            if (! $this->visibility->actsOnRequests($actor)) {
                throw new AuthorizationException(
                    'Only active staff of an active verified facility can link a blood unit to a request slot.'
                );
            }

            $request = $slot->request()->firstOrFail();

            // R5.2: an unverified-facility request is exclusive to the single
            // donation or earmark that created it. Nothing else - not this
            // facility acting again, not any other facility - may link a unit
            // to one of its slots, which is exactly what this action does.
            if ($request->from_unverified_bsf_id !== null) {
                throw new AuthorizationException(
                    'A request on behalf of an unverified facility\'s patient can only be filled by the donation or earmark that created it.'
                );
            }

            // R7.4: a published request is linkable network-wide, an unpublished
            // one only by its own facility. Reusing the visibility rule rather
            // than restating it is what keeps the two from disagreeing.
            if (! $this->visibility->mayView($request, $actor)) {
                throw ValidationException::withMessages([
                    'request_unit_id' => 'This blood request is not one your facility can act on.',
                ]);
            }

            $unit = BloodUnit::query()
                ->whereKey(trim($validated['unit_serial']))
                ->lockForUpdate()
                ->first();

            if ($unit === null) {
                throw ValidationException::withMessages([
                    'unit_serial' => 'No blood unit with that serial number exists.',
                ]);
            }

            $this->assertHeldBy($unit, $actor);

            $slot = $this->matcher->earmarkStoredUnit($slot, $unit, $handlingBsf, $actor, $note, $batchId);

            // R4.2.7: a stored unit set aside for another facility's request tells that facility a unit is coming
            // (nothing is sent for a unit linked to the holder's own request).
            // R4.2.10: a unit joining a batch is told of once for the whole batch, by the batch's own action.
            if ($batchId === null && $request->fromBsfVerified !== null && $unit->refresh()->destination_bsf_id !== null) {
                $this->incomingReservations->notify($unit, $request->fromBsfVerified);
            }

            $this->requests->recompute($slot->request, $actor);

            return $slot;
        });
    }

    private function assertHeldBy(BloodUnit $unit, BsfStaffAccount $actor): void
    {
        if ((int) $unit->kept_by_verified_bsf !== (int) $actor->bsf_verified_id) {
            throw new AuthorizationException(
                'A facility can only link a blood unit it currently holds.'
            );
        }
    }

    private function assertVersion(BloodRequestUnit $slot, ?int $baseVersion): void
    {
        if ($baseVersion !== null && (int) $baseVersion !== (int) $slot->version) {
            throw ValidationException::withMessages([
                'version' => 'This record was modified by another user. Please refresh and try again.',
            ]);
        }
    }
}
