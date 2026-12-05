<?php

namespace App\Actions;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\BloodUnitTimelineCorrection;
use App\Services\BloodUnits\IssuanceReturnWindow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.6: a unit handed back unopened.
 *
 * Two paths, one action, because the requirement treats them as the same event
 * recorded at different times:
 *
 *  - While the unit is still ISSUED, this is an ordinary live return and goes
 *    through the lifecycle table (ISSUED → STORED).
 *  - Once the scheduled job has resolved the window to ISSUED_UNRETURNED, the
 *    event is the same return, simply recorded late. That is R4.2.6's
 *    correction, which "reuses the same voided_at/voided_by mechanism as
 *    R4.2.8" — so it reuses R4.2.8's *service* and nothing more, because the two
 *    corrections have genuinely different preconditions. There is in fact
 *    nothing to void on this path: the lapse recorded a status, not a row.
 *
 * Two differences from R4.2.8's correction, both required here and neither
 * shared with it:
 *
 *  - There is no lock on ISSUED_UNRETURNED. It is "terminal in normal
 *    operation" but correctable indefinitely, since nothing tracks a hard
 *    physical fact past it. R4.2.8's DISCARDED lock still applies, because a
 *    confirmed disposal is exactly such a fact.
 *  - The slot reversion applies to BOTH paths. R4.2.8 deliberately leaves slots
 *    alone, because its scenarios say nothing about them; here R5.2 states
 *    plainly that the slot reverts whether the return is live or backdated.
 *
 * `occurredAt` defaults to now, but a genuine in-window return is often recorded
 * a moment after the fact — so it is a real input, not a formality. Either way
 * it must land inside the window the issuance opened.
 */
class RecordReturnedUnopenedAction
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitCustody $custody,
        private readonly BloodUnitTimelineCorrection $correction,
        private readonly IssuanceReturnWindow $window,
        private readonly RecordRequestUnitProgressAction $progress,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    public function handle(
        BloodUnit $unit,
        BsfStaffAccount $actor,
        ?Carbon $occurredAt = null,
        ?string $notes = null,
        ?int $baseVersion = null,
    ): BloodUnit {
        $validated = Validator::make(['notes' => $notes], [
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        $occurredAt ??= now();

        $returned = DB::transaction(function () use ($unit, $actor, $occurredAt, $validated, $baseVersion): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertHeldBy($unit, $actor);
            if (! in_array($unit->status, [BloodUnitStatus::Issued, BloodUnitStatus::IssuedUnreturned], true)) {
                throw ValidationException::withMessages([
                    'status' => sprintf(
                        'A blood unit that is %s cannot be recorded as returned unopened.',
                        $unit->status->getLabel(),
                    ),
                ]);
            }

            if ($occurredAt->gt(now())) {
                throw ValidationException::withMessages([
                    'occurred_at' => 'That time is in the future.',
                ]);
            }

            $this->window->assertInsideWindow($unit, $occurredAt);

            // R4.2.6: a unit that had already expired when it came back is not a return to storage.
            if ($unit->expiration !== null && $occurredAt->gte($unit->expiration)) {
                throw ValidationException::withMessages([
                    'occurred_at' => 'This unit had expired by then, so it cannot be returned to storage.',
                ]);
            }

            if ($unit->status === BloodUnitStatus::Issued) {
                $this->recordLive($unit, $actor, $occurredAt, $validated['notes'] ?? null);
            } else {
                $this->recordLate($unit, $actor, $occurredAt, $validated['notes'] ?? null);
            }

            $this->revertSlot($unit, $actor, $occurredAt);

            // R4.2.6: the re-entry check, in the same transaction. A unit that came back before it expired and is
            // recorded after goes straight on to To discard, the Expired entry dated at its expiration, and its
            // request slot is released with it.
            $this->expiry->settle($unit->refresh());

            return $unit->refresh();
        });

        return $returned;
    }

    private function recordLive(BloodUnit $unit, BsfStaffAccount $actor, Carbon $occurredAt, ?string $notes): void
    {
        $this->lifecycle->record(
            $unit,
            BloodUnitAction::ReturnedUnopened,
            $actor,
            description: 'Returned unopened within the issuance window.',
            notes: $notes,
            occuredAt: $occurredAt,
            requestId: $unit->request_id,
            requestUnitId: $unit->request_unit_id,
        );
    }

    /**
     * R4.2.6's correction: the auto-resolve was wrong, because the unit really
     * did come back.
     *
     * There is no erroneous row to retire here — the lapse wrote a status and
     * no timeline entry (v13's consolidated table leaves that row's action cell
     * unnamed), so overwriting the status *is* the correction. The accurate
     * return is inserted directly rather than through the lifecycle service: a
     * backdated event is by definition not a legal transition out of the unit's
     * current status, so letting the table derive a status would defeat the
     * recompute. Same reasoning, and same shape, as R4.2.8's correction.
     *
     * The recompute lands on the entry inserted above, ordered by `occured_at`,
     * and yields STORED — which is v13's stated outcome for this path.
     */
    private function recordLate(BloodUnit $unit, BsfStaffAccount $actor, Carbon $occurredAt, ?string $notes): void
    {
        $this->correction->assertCorrectable($unit);

        $unit->timeline()->create([
            'action' => BloodUnitAction::ReturnedUnopened,
            'recorded_by' => $actor->getKey(),
            'bsf_verified_id_at_time' => $unit->kept_by_verified_bsf,
            'description' => 'Late-recorded return unopened, correcting the lapsed return window.',
            'notes' => $notes,
            'occured_at' => $occurredAt,
            'request_id' => $unit->request_id,
            'request_unit_id' => $unit->request_unit_id,
        ]);

        $this->correction->recomputeStatus($unit);
    }

    /**
     * R5.2: ISSUED reverts to ON_SITE. MARKED_ON_SITE already derives ON_SITE,
     * so no new request_unit_action is needed (R5.2 states this explicitly).
     *
     * R7.5-05: the slot row inherits the return's own event time. On the late
     * path that time is backdated, so without this the slot row would sort as
     * the newest thing in the unified log — above the corrected unit event
     * that produced it.
     */
    private function revertSlot(BloodUnit $unit, BsfStaffAccount $actor, Carbon $occurredAt): void
    {
        if ($unit->request_unit_id === null) {
            return;
        }

        $slot = $unit->requestUnit()->lockForUpdate()->first();

        if ($slot === null || $slot->status !== RequestUnitStatus::Issued) {
            return;
        }

        $slot = $this->progress->handle(
            $slot,
            RequestUnitAction::MarkedOnSite,
            $actor,
            occuredAt: $occurredAt,
        );

        $this->requests->recompute($slot->request, $actor);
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
