<?php

namespace App\Actions;

use App\Enums\BloodUnitAction;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitCrossmatch;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Support\BloodUnitEventTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.6: a unit leaving controlled storage.
 *
 * The gate is two-sided and has no exception: a linked request slot, and a
 * passed crossmatch for that unit's (unit, request) pairing. Issuing straight
 * out of general inventory is not a thing this system can do — every issuance
 * needs a real patient behind it.
 *
 * Inter-facility transfer is deliberately untouched by this gate. A unit sent to
 * another facility's inventory uses R4.2.7's `TRANSFERRED` and is never ISSUED,
 * so a transfer-destined unit cannot be "issued" by this action even though it
 * may be linked to a slot.
 *
 * Nothing here touches `audits`: R4.2 is a dedicated domain log.
 */
class IssueBloodUnitAction
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitCustody $custody,
        private readonly BloodUnitCrossmatch $crossmatch,
        private readonly RecordRequestUnitProgressAction $progress,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    /**
     * R4.2.5: crossmatching "may occur ... optionally at the moment of issuance
     * (skippable for emergencies)".
     *
     * The permission is staff-held rather than keyed to a flag. R5.1 states that
     * `is_emergency` is "presentational only: no notification and no fulfillment
     * behavior depends on it", and issuing a unit *is* fulfillment behavior, so
     * that column cannot be the trigger without breaking R5.1. The requirements
     * name no other emergency signal, so the assertion below is the whole of it:
     * the staff member in front of the patient decides, and the skip is written
     * into the ISSUED row so the next reader can see it happened.
     *
     * @param  bool  $emergencyCrossmatchSkip  staff asserts the pairing could not
     *                                         be crossmatched in time
     */
    public function handle(
        BloodUnit $unit,
        BsfStaffAccount $actor,
        ?string $notes = null,
        ?int $baseVersion = null,
        bool $emergencyCrossmatchSkip = false,
        ?string $occurredAt = null,
    ): BloodUnit {
        $validated = Validator::make(['notes' => $notes], [
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        // R4.2.8: an expired unit is settled and refused before anything else.
        $this->expiry->assertUsable($unit);

        return DB::transaction(function () use ($unit, $actor, $validated, $baseVersion, $emergencyCrossmatchSkip, $occurredAt): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertHeldBy($unit, $actor);

            $crossmatched = $this->assertIssuable($unit, $emergencyCrossmatchSkip);

            $linkedSlotId = $unit->request_unit_id;
            // Now, or the time staff state: never in the future, never before the unit's previous event.
            $occuredAt = BloodUnitEventTime::resolve($unit, $occurredAt !== null ? Carbon::parse($occurredAt) : null, now());

            $this->lifecycle->record(
                $unit,
                BloodUnitAction::Issued,
                $actor,
                description: ($crossmatched
                    ? 'Issued from controlled storage.'
                    : 'Issued from controlled storage without a passed crossmatch, under the R4.2.5 emergency skip.')
                    // R4.2.8: expiring later today is the facility's call, but the
                    // record shows it was made with the unit this close to expiry.
                    .($this->expiry->expiresToday($unit)
                        ? ' Issued on its expiration day, before it expires at '.$unit->expiration->format('g:i A').'.'
                        : ''),
                notes: $validated['notes'] ?? null,
                occuredAt: $occuredAt,
                requestId: $unit->request_id,
                requestUnitId: $linkedSlotId,
            );

            // R5.2: ISSUED is derived from the unit's own status, never picked.
            $slot = $unit->requestUnit()->lockForUpdate()->first();

            if ($slot !== null) {
                $slot = $this->progress->handle($slot, RequestUnitAction::Issued, $actor, occuredAt: $occuredAt);
                $this->requests->recompute($slot->request, $actor);
            }

            return $unit->refresh();
        });
    }

    /**
     * @return bool whether the issue stands without a skip: the pair had a passed crossmatch on file (every component
     *              is crossmatched, R4.2.5)
     */
    private function assertIssuable(BloodUnit $unit, bool $emergencyCrossmatchSkip = false): bool
    {
        if ($unit->request_unit_id === null) {
            throw ValidationException::withMessages([
                'request_unit_id' => 'A blood unit can only be issued against a request slot.',
            ]);
        }

        // R4.2.6: the unit must be physically at the requesting facility. The
        // emergency skip below replaces the crossmatch only, never the transit.
        if ($unit->requestUnit()->first()?->status !== RequestUnitStatus::OnSite) {
            throw ValidationException::withMessages([
                'request_unit_id' => 'A blood unit can only be issued once its request slot is on site at the requesting facility.',
            ]);
        }

        // The pairing, not the unit: a pass against a different request's
        // patient says nothing about this one (R4.2.5).
        if ($unit->request_id !== null
            && $this->crossmatch->hasPassed($unit, $unit->request_id)) {
            return true;
        }

        if ($emergencyCrossmatchSkip) {
            return false;
        }

        throw ValidationException::withMessages([
            'request_unit_id' => 'This unit has no passed crossmatch on file for its request, so it cannot be issued.',
        ]);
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
