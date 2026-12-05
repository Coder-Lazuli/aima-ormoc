<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DerivationType;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R4.2 - the one place a blood unit's legal transitions live.
 *
 * The consolidated action/status reference table at the end of R4.2 is
 * transcribed here as `action x current status -> next status`, so the domain
 * and the eventual Filament action visibility (R4.2 phase 9) read the same
 * mapping and cannot drift apart.
 *
 * Every caller-owned concern deliberately stays with the calling Action, which
 * already owns it for R4.1: re-locking the row, the OCC `version` check, and
 * authorization. This service owns only the transition itself - assert, derive,
 * write the unit, append the domain-log row.
 */
class BloodUnitLifecycleService
{
    /**
     * The consolidated table. `null` means the action is not legal from that
     * status, which is how a terminal status, a wrong-path derivation, and a
     * screening result on an already-stored unit are all rejected.
     */
    public function nextStatus(BloodUnitAction $action, BloodUnitStatus $currentStatus): ?BloodUnitStatus
    {
        return match ($action) {
            // R4.2.1: the collection decision is final - a unit that was not
            // processed at collection is QUARANTINED and can never reach
            // PROCESSED_TO_COMPONENT later.
            BloodUnitAction::ProcessedToComponent => $currentStatus === BloodUnitStatus::Processing
                ? BloodUnitStatus::ProcessedToComponent
                : null,

            // R4.2.2: a child is created already awaiting the shared screening
            // result, regardless of how many further steps removed it is.
            BloodUnitAction::ProcessedFromWholeBlood => $currentStatus === BloodUnitStatus::Processing
                ? BloodUnitStatus::Quarantined
                : null,

            // R4.2.2/R4.2.4: a terminal root still receives its own
            // traceability-only result row; the status does not move.
            BloodUnitAction::PassedScreening, BloodUnitAction::FailedScreening => match ($currentStatus) {
                BloodUnitStatus::Quarantined => $action === BloodUnitAction::PassedScreening
                    ? BloodUnitStatus::Stored
                    : BloodUnitStatus::ToDiscard,
                BloodUnitStatus::ProcessedToComponent => BloodUnitStatus::ProcessedToComponent,
                // A member that expired or was discarded while the result was
                // pending still records the donation's outcome for traceability,
                // exactly as the terminal root does; its status does not move.
                BloodUnitStatus::ToDiscard => BloodUnitStatus::ToDiscard,
                // "STORED-source rows take no screening action" - a unit that
                // already reached STORED is screened out of this path entirely.
                default => null,
            },

            // R4.2.3: only a unit that has passed screening is split, so the parent is untouched
            // and the child, made from released stock, starts STORED too. A quarantined unit may still
            // fail its screening, and every aliquot of it would then have to be discarded with it.
            BloodUnitAction::Aliquoted, BloodUnitAction::AliquotedFromParent => $currentStatus === BloodUnitStatus::Stored
                ? BloodUnitStatus::Stored
                : null,

            // R4.2.5: crossmatching never touches status or expiration.
            BloodUnitAction::PassedCrossmatching, BloodUnitAction::FailedCrossmatching => $currentStatus === BloodUnitStatus::Stored
                ? BloodUnitStatus::Stored
                : null,

            BloodUnitAction::Issued => $currentStatus === BloodUnitStatus::Stored
                ? BloodUnitStatus::Issued
                : null,

            // R4.2.6: the 30-minute window lapsing has no action at all. v13's
            // consolidated table leaves that row's action cell unnamed, so the
            // lapse is not expressible here - ResolveIssuedReturnWindows writes
            // the ISSUED_UNRETURNED status straight to the unit instead.
            BloodUnitAction::ReturnedUnopened => $currentStatus === BloodUnitStatus::Issued
                ? BloodUnitStatus::Stored
                : null,

            // R4.2.7: reserving or clearing a destination is itself a recorded
            // event, but never a status change.
            BloodUnitAction::Reserved, BloodUnitAction::ReservationCleared => $currentStatus === BloodUnitStatus::Stored
                ? BloodUnitStatus::Stored
                : null,

            // R4.2.10: moving a unit between batches changes no status; it is stored, or still in screening.
            BloodUnitAction::Moved => in_array($currentStatus, [BloodUnitStatus::Stored, BloodUnitStatus::Quarantined], true)
                ? $currentStatus
                : null,

            // R4.2.7: courier handoff. The caller passes the sender's own status
            // (STORED) and chooses the destination kind.
            BloodUnitAction::Transferred => $currentStatus === BloodUnitStatus::Stored
                ? BloodUnitStatus::InTransit
                : null,

            // R4.2.7: delivery returned to sender, or the receiver confirmed.
            BloodUnitAction::Stored => in_array($currentStatus, [
                BloodUnitStatus::InTransit,
                BloodUnitStatus::TransferredOutOfSystem,
            ], true) ? BloodUnitStatus::Stored : null,

            // R4.2.8: the expiry timer reaches every non-terminal status.
            BloodUnitAction::Expired => $currentStatus->isTerminal() ? null : BloodUnitStatus::ToDiscard,

            // R4.2.8: the physical disposal of a unit awaiting discard, or of one staff discard before it gets
            // there (processing, quarantined or stored). Issued, handed over, processed and discarded units are
            // closed to it.
            BloodUnitAction::Discarded => in_array($currentStatus, self::discardable(), true)
                ? BloodUnitStatus::Discarded
                : null,

            // COLLECTED is written by CompleteDonationAction in the same
            // transaction that mints the row, with the staff decision already
            // applied as the initial status - there is no prior status to
            // derive from.
            BloodUnitAction::Collected => null,

            // R4.2.9: ADDED is the same shape as COLLECTED. An
            // outside-sourced unit is minted already STORED (or already
            // TO_DISCARD if it arrived past expiration), so there is no prior
            // status either - and R4.2's consolidated table carries no ADDED
            // row, because the action is the unit's creation rather than a
            // transition between two states. AddUnitFromOutsideAction writes
            // the row itself, exactly as CompleteDonationAction does.
            BloodUnitAction::Added => null,
        };
    }

    /**
     * R4.2: the actions legal from a status, for driving UI visibility.
     *
     * @return list<BloodUnitAction>
     */
    public function availableActions(BloodUnitStatus $status): array
    {
        return array_values(array_filter(
            BloodUnitAction::cases(),
            fn (BloodUnitAction $action): bool => $this->nextStatus($action, $status) !== null,
        ));
    }

    /**
     * R4.2.2/R4.2.3: create one unit derived from another, with its starting
     * domain-log row, in the caller's transaction.
     *
     * The child's status is derived from the parent's through the same
     * consolidated table every other transition uses - a produced child of a
     * PROCESSING root is QUARANTINED, an aliquot of a STORED unit is STORED.
     *
     * `parent_id` and `root_id` are set here and never again: that
     * write-once property is what makes a lineage cycle structurally impossible
     * (R4.2.2), since nothing can ever re-point a parent.
     *
     * Facts about the donation are inherited (type, Rh, anticoagulant, storage
     * range, donor, custody, source facility, collection time). Facts
     * about the derived product are not: the caller supplies the component, its
     * volumes and its expiration, because a component does not share the
     * whole-blood shelf life. The request association is deliberately NOT
     * inherited - a child only receives request_id at the moment it is matched
     * to a slot (R4.2.2). Infectious markers and the final-screened stamp stay
     * NULL: the shared donation result is not in yet, and R4.2.4 applies it to
     * every unit in the family.
     *
     * @param  array<string, mixed>  $attributes  the child's own columns
     */
    public function createDerived(
        BloodUnit $parent,
        BloodUnitAction $startingAction,
        DerivationType $derivationType,
        array $attributes,
        BsfStaffAccount $actor,
        ?string $description = null,
        ?Carbon $occuredAt = null,
    ): BloodUnit {
        $childStatus = $this->nextStatus($startingAction, $parent->status);

        if ($childStatus === null) {
            throw ValidationException::withMessages([
                'status' => sprintf(
                    'A blood unit that is %s cannot be the source of a %s.',
                    $parent->status->getLabel(),
                    $startingAction->getLabel(),
                ),
            ]);
        }

        $child = BloodUnit::create([
            'serial_number' => (string) Str::uuid(),
            'derivation_type' => $derivationType,
            'parent_id' => $parent->getKey(),
            'root_id' => $parent->root_id,
            'type' => $parent->type,
            'rh_factor' => $parent->rh_factor,
            // Inherited by default and overridden by a component yield
            // (R4.2.2); an aliquot is the same product in a smaller volume, so
            // it keeps the parent's component untouched (R4.2.3).
            'component' => $parent->component,
            'anticoagulant' => $parent->anticoagulant,
            'additive_solution' => $parent->additive_solution,
            'min_temp_c' => $parent->min_temp_c,
            'max_temp_c' => $parent->max_temp_c,
            'donor_id' => $parent->donor_id,
            'collection' => $parent->collection,
            'kept_by_verified_bsf' => $parent->kept_by_verified_bsf,
            'source_bsf_id' => $parent->source_bsf_id,
            'status' => $childStatus,
            'version' => 1,
            'added_by' => $actor->getKey(),
            'added_at' => now(),
            'updated_by' => $actor->getKey(),
            'updated_at' => now(),
            ...$attributes,
        ]);

        $child->timeline()->create([
            'action' => $startingAction,
            'recorded_by' => $actor->getKey(),
            'bsf_verified_id_at_time' => $child->kept_by_verified_bsf,
            'description' => $description ?? $startingAction->getLabel().'.',
            'occured_at' => $occuredAt ?? now(),
        ]);

        return $child;
    }

    /**
     * The statuses a unit can be discarded from: one awaiting discard, or one the facility has in hand that is
     * not closed.
     *
     * @return list<BloodUnitStatus>
     */
    public static function discardable(): array
    {
        return [
            BloodUnitStatus::Processing,
            BloodUnitStatus::Quarantined,
            BloodUnitStatus::Stored,
            BloodUnitStatus::ToDiscard,
        ];
    }

    /**
     * R4.2.2/R4.2.3/R4.2.4: derivation is blocked from a unit that failed
     * screening, and an aliquot cannot be derived from at all. Both are stated
     * as enforcement on the derivation rules themselves, and together with the
     * write-once parent_id they are what make a lineage cycle structurally
     * impossible without a separate runtime check.
     */
    public function assertDerivable(BloodUnit $parent): void
    {
        if ($parent->status === BloodUnitStatus::ToDiscard) {
            throw ValidationException::withMessages([
                'status' => 'A blood unit awaiting discard cannot be the source of a derived unit.',
            ]);
        }

        if ($parent->derivation_type === DerivationType::Aliquot) {
            throw ValidationException::withMessages([
                'status' => 'An aliquot cannot be split or processed any further.',
            ]);
        }
    }

    /**
     * R4.2: the single write path for one blood-unit event.
     *
     * Appends the domain-log row and moves the unit, together. Callers run this
     * inside their own transaction alongside whatever else the event implies
     * (slot status, request status, donor deferral).
     *
     * `bsf_verified_id_at_time` is taken from the unit's current custodian at
     * insert and never modified afterwards - R7.4's facility-tier visibility
     * rule depends on that row being a historical fact, not a live pointer.
     *
     * A null actor marks a system-triggered row (R4.2.8's expiry timer), which
     * is what `recorded_by IS NULL` signals - the same pattern `audits`
     * uses for `is_system`.
     *
     * @param  array<string, mixed>  $attributes  extra blood_units columns to write with the derived status
     * @param  BloodUnitStatus|null  $statusOverride  target status where the source documents a divergence from the default derivation - R4.2.7's TRANSFERRED (IN_TRANSIT for a verified destination, TRANSFERRED_OUT_OF_SYS for an unverified one) and its re-entry (STORED, or TO_DISCARD once past expiration). Legality is still decided by the table; only the destination differs.
     */
    public function record(BloodUnit $unit,
        BloodUnitAction $action,
        ?BsfStaffAccount $actor,
        array $attributes = [],
        ?string $description = null,
        ?string $notes = null,
        ?Carbon $occuredAt = null,
        ?string $requestId = null,
        ?int $requestUnitId = null,
        ?BloodUnitStatus $statusOverride = null,
        ?string $batchId = null,
        ?int $patientId = null,
    ): BloodUnit {
        $nextStatus = $this->nextStatus($action, $unit->status);

        if ($nextStatus === null) {
            throw ValidationException::withMessages([
                'status' => sprintf(
                    'A blood unit that is %s cannot accept the %s event.',
                    $unit->status->getLabel(),
                    $action->getLabel(),
                ),
            ]);
        }

        $write = [
            ...$attributes,
            'status' => $statusOverride ?? $nextStatus,
            'version' => $unit->version + 1,
        ];

        // A system-triggered write (no actor) still moves updated_at; only
        // updated_by, which names a person, stays untouched.
        $write['updated_at'] = now();

        if ($actor !== null) {
            $write['updated_by'] = $actor->getKey();
        }

        $unit->update($write);

        $unit->timeline()->create([
            'action' => $action,
            'recorded_by' => $actor?->getKey(),
            'bsf_verified_id_at_time' => $unit->kept_by_verified_bsf,
            'description' => $description ?? $action->getLabel().'.',
            'notes' => $notes,
            'occured_at' => $occuredAt ?? now(),
            'request_id' => $requestId,
            'request_unit_id' => $requestUnitId,
            'patient_id' => $patientId,
            'batch_id' => $batchId,
        ]);

        return $unit;
    }

    /**
     * R4.2.10: an event of a unit's life in a batch (added, removed, moved), written with the batch it is about. It never
     * changes the unit's status, and a unit still in screening may be in a batch as well as a stored one, unlike the plain
     * RESERVED of R4.2.7, which is for stored units alone and stays as it is.
     *
     * @param  array<string, mixed>  $attributes  the unit's own columns the event changes (its batch and destination)
     */
    public function recordInBatch(
        BloodUnit $unit,
        BloodUnitAction $action,
        ?BsfStaffAccount $actor,
        ?string $batchId,
        array $attributes,
        string $description,
        ?string $notes = null,
        ?Carbon $occuredAt = null,
    ): BloodUnit {
        // A unit past its expiration and awaiting discard can still be taken out of a batch; none can be put in one.
        $allowed = $action === BloodUnitAction::ReservationCleared
            ? [BloodUnitStatus::Stored, BloodUnitStatus::Quarantined, BloodUnitStatus::ToDiscard]
            : [BloodUnitStatus::Stored, BloodUnitStatus::Quarantined];

        if (! in_array($unit->status, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => sprintf(
                    'A blood unit that is %s cannot be in a batch.',
                    $unit->status->getLabel(),
                ),
            ]);
        }

        // A null actor is the system (a decommission settling units), as in `record`.
        $unit->update([
            ...$attributes,
            'version' => $unit->version + 1,
            'updated_at' => now(),
            ...($actor === null ? [] : ['updated_by' => $actor->getKey()]),
        ]);

        $unit->timeline()->create([
            'action' => $action,
            'recorded_by' => $actor?->getKey(),
            'bsf_verified_id_at_time' => $unit->kept_by_verified_bsf,
            'description' => $description,
            'notes' => $notes,
            'occured_at' => $occuredAt ?? now(),
            'batch_id' => $batchId,
        ]);

        return $unit;
    }
}
