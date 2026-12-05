<?php

namespace App\Actions;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\RequestUnitAction;
use App\Enums\ScreeningMarker;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\BloodDrives\DriveWillingSweeper;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\IncomingReservationNotifier;
use App\Services\Donations\BloodRequestSlotMatcher;
use App\Services\Donors\DonorBloodTypeRecord;
use App\Support\BloodUnitEventTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.4 - the shared donation screening result and its cascade.
 *
 * Pilot-tube testing happens once per donation, not per derived unit, so the
 * result is recorded once and applied to every unit sharing the root's
 * root_id. Each unit still gets its own domain-log row, so the
 * per-unit history is intact even though the underlying test was single.
 */
class RecordScreeningResultAction
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitCustody $custody,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly DriveWillingSweeper $sweeper,
        private readonly IncomingReservationNotifier $incomingReservations,
        private readonly BloodUnitExpiry $expiry,
        private readonly DonorBloodTypeRecord $bloodTypes,
    ) {}

    /**
     * R4.2.4: the five infectious-disease markers, in the column order v13's
     * R4.2.9 and R8.2 name them. A single donation-level result is a
     * single pilot-tube test, so the same set is written to every unit in the
     * family - which is exactly what "screening is performed once per donation"
     * means in practice.
     *
     * @return array<string, bool>
     */
    private const MARKERS = [
        'malaria' => false,
        'syphilis_tpha' => false,
        'hbsag' => false,
        'hiv_ag_ab' => false,
        'anti_hcv' => false,
    ];

    /**
     * @param  array{result?: string, reactive?: list<string>, blood_group?: ?string, notes?: ?string, occurred_at?: ?string}  $data
     * @return Collection<int, BloodUnit> every unit the result was applied to
     */
    public function handle(
        BloodUnit $unit,
        array $data,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
    ): Collection {
        // B79: the result is due before the donation's whole-blood unit expires. Past that, the units still waiting for
        // it are held for discard here, before the check below, and settled on their own so a refusal cannot undo it.
        $this->expiry->settleDonation($unit);

        return DB::transaction(function () use ($unit, $data, $actor, $baseVersion): Collection {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertHeldBy($unit, $actor);

            $validated = $this->validate($data);
            $passed = $validated['result'] === 'PASSED';
            // The tests staff ticked as reactive (the form sends them); null when only a result was given.
            $reactive = isset($validated['reactive']) ? array_values($validated['reactive']) : null;
            $action = $passed ? BloodUnitAction::PassedScreening : BloodUnitAction::FailedScreening;
            $recordedAt = now();
            $stated = isset($validated['occurred_at']) ? Carbon::parse($validated['occurred_at']) : null;

            // R4.2.4: the family is resolved by the write-once root id, with no
            // recursive walk up the parent chain.
            $all = BloodUnit::query()
                ->where('root_id', $unit->root_id)
                ->orderBy('serial_number')
                ->lockForUpdate()
                ->get();

            // A unit whose disposal is confirmed is closed; its history stays as is.
            $family = $all->reject(fn (BloodUnit $member): bool => $member->status === BloodUnitStatus::Discarded)->values();

            // R4.2.4: the result is recorded once. Without a unit still waiting for it, the result is recorded on the donation
            // alone (B167) when it never had one, and refused when it already has.
            if (! $family->contains(fn (BloodUnit $member): bool => $member->status === BloodUnitStatus::Quarantined)) {
                return $this->recordWithoutWaitingUnits($all, $unit, $validated, $actor, $stated, $recordedAt);
            }

            $occuredAt = BloodUnitEventTime::resolve($unit, $stated, $recordedAt);

            // The one result lands on every member of the donation, so the stated time may not precede any of their events.
            $family->each(fn (BloodUnit $member) => BloodUnitEventTime::resolve($member, $stated, $recordedAt));

            // B167: the screening confirms the blood type. A different one is the laboratory's finding, and it replaces the type
            // the collection copied from the initial screening on every unit of the donation (all still waiting for this result).
            $attempt = DonationAttempt::query()->where('collected_blood_id', $unit->root_id)->first();
            $from = $this->group($unit->type, $unit->rh_factor);
            $to = $validated['blood_group'] ?? $from;
            $changed = $to !== $from;
            $newType = substr($to, 0, -1);
            $newRh = str_ends_with($to, '+') ? 'POSITIVE' : 'NEGATIVE';

            // Another facility asked for a type of this donation's blood: a different one is no use to it, so the units leave
            // its batch and reservation, as units of a failed result do. A facility that left the type to the donor's own keeps them.
            $wished = $attempt !== null && $attempt->request_id === null && $attempt->walkin_blood_type !== null && $attempt->walkin_rh_factor !== null
                ? $this->group($attempt->walkin_blood_type, $attempt->walkin_rh_factor)
                : null;
            $leavesFacility = $changed && $wished !== null && $wished !== $to;

            // R4.2.10: a unit that fails is no use to the facility it was set aside for, so a unit of the facility's stock (one
            // linked to a request slot is unlinked below) leaves its batch and its reservation.
            $setAside = [];

            $applied = $family->map(function (BloodUnit $member) use ($action, $actor, $passed, $occuredAt, $reactive, $validated, $changed, $from, $to, $newType, $newRh, $leavesFacility, &$setAside): BloodUnit {
                $stock = (! $passed || $leavesFacility) && $member->destination_bsf_id !== null && $member->request_unit_id === null;
                $batchId = $stock ? $member->batch_id : null;

                $recorded = $this->lifecycle->record(
                    $member,
                    $action,
                    $actor,
                    attributes: [
                        ...$this->screeningAttributes($passed, $actor, $occuredAt, $reactive),
                        ...($changed ? ['type' => $newType, 'rh_factor' => $newRh] : []),
                        ...($batchId === null ? [] : ['batch_id' => null]),
                    ],
                    // B76: never names a test; the markers are seen only through a reveal.
                    description: ($passed ? 'Donation screening passed.' : 'Donation screening failed.')
                        .($changed ? " Blood type changed from {$from} to {$to}." : ''),
                    notes: $validated['notes'] ?? null,
                    occuredAt: $occuredAt,
                    batchId: $batchId,
                );

                if ($stock) {
                    $setAside[] = ['unit' => $recorded, 'batch' => $batchId];
                }

                return $recorded;
            });

            // B167: the donor's record follows the laboratory's finding, unless a more recent result is on record.
            if ($changed && $attempt !== null) {
                $donor = Donor::query()->whereKey($attempt->donor_id)->lockForUpdate()->first();

                if ($donor !== null) {
                    $this->bloodTypes->followLateResult($donor, $newType, $newRh, $occuredAt, $actor, $attempt);
                }
            }

            if ($passed) {
                // A unit linked to a request of another type no longer fits it: the slot is unlinked and reopened.
                if ($changed) {
                    $applied = $this->unlinkMismatched($applied, $to, $actor, $occuredAt);
                }

                $this->releaseSetAside($setAside, $actor);
                $this->advanceLinkedSlots($applied, $actor, $occuredAt);
                $this->tellFacilitiesOfStoredUnits($applied, $unit);

                return $applied;
            }

            // R4.2.4: a failing result is a reactive test, and a reactive test always defers the donor
            // permanently. It is part of the same staff transaction - never a separate, later step.
            $this->recordDeferral($unit, $actor, $occuredAt);

            $this->revertLinkedSlots($applied, $actor, $occuredAt);
            $this->releaseSetAside($setAside, $actor);

            return $applied;
        }, 3);
    }

    /**
     * R4.2.4: the screening record itself, written onto every unit the result
     * was applied to.
     *
     * `final_screened_by`/`final_screened_at` are written either way - the test
     * was performed, and who performed it and when is a fact about the donation
     * regardless of its outcome.
     *
     * The five markers are written on a PASS only. They are per-marker
     * non-reactivity flags, and a pass is exactly the case where all five are
     * known non-reactive - which is what v13 requires for a unit that has
     * actually reached `STORED` ("never a unit that's actually reached STORED,
     * regardless of how it got there"), and what R8.2's full-label gate later
     * reads.
     *
     * A FAIL with no test named does NOT stamp all five `false`; with the reactive tests named by staff, those
     * are `true` and the others `false`. The single
     * pilot-tube result does not say which marker was reactive, and asserting
     * non-reactivity across the board on a donation that failed its test would
     * be a false clinical record in the dangerous direction. Such a unit is
     * `TO_DISCARD` and permanently barred from derivation, issuance and
     * labelling, so the outcome itself is unambiguous from its status and its
     * `FAILED_SCREENING` timeline row without overloading the marker fields.
     *
     * @return array<string, mixed>
     */
    private function screeningAttributes(bool $passed, BsfStaffAccount $actor, Carbon $occuredAt, ?array $reactive = null): array
    {
        $actor->loadMissing('user');

        $attributes = [
            'final_screened_by' => $actor->user?->getFilamentName(),
            'final_screened_at' => $occuredAt,
        ];

        if ($passed) {
            return [...$attributes, ...self::MARKERS];
        }

        // Staff said which tests reacted: those are reactive and the rest are non-reactive.
        if ($reactive !== null) {
            return [...$attributes, ...collect(ScreeningMarker::cases())->mapWithKeys(
                fn (ScreeningMarker $marker): array => [$marker->value => in_array($marker->value, $reactive, true)],
            )->all()];
        }

        return $attributes;
    }

    /**
     * R4.2.1/R5.2: a passed result advances each linked slot to ON_SITE or
     * READY_FOR_PICKUP, per the shared derivation rule.
     *
     * R7.5-05: the derived slot row inherits the screening event's own time, so
     * a backdated result cannot leave a slot row stranded at the top of the
     * unified log.
     *
     * @param  Collection<int, BloodUnit>  $applied
     */
    private function advanceLinkedSlots(Collection $applied, BsfStaffAccount $actor, Carbon $occuredAt): void
    {
        $applied
            ->filter(fn (BloodUnit $member): bool => $member->request_unit_id !== null)
            ->each(function (BloodUnit $member) use ($actor, $occuredAt): void {
                $this->matcher->advanceAfterScreening($member, $actor, $occuredAt);
            });
    }

    /**
     * R4.1/R4.2.4: units of a donation made for another facility's stock are reserved for it from collection, but
     * the facility is told only now, when they are stored: one notice listing them (one for each batch they are in). A unit linked to a request
     * slot is the request's business, and a failed result tells nobody.
     *
     * @param  Collection<int, BloodUnit>  $applied
     */
    private function tellFacilitiesOfStoredUnits(Collection $applied, BloodUnit $unit): void
    {
        $attemptId = DonationAttempt::query()->withoutGlobalScopes()->where('collected_blood_id', $unit->root_id)->value('id');

        $applied
            ->filter(fn (BloodUnit $member): bool => $member->status === BloodUnitStatus::Stored
                && $member->destination_bsf_id !== null
                && $member->request_unit_id === null)
            // A facility's units may sit in more than one batch (one a courier has since taken): each batch is named in its own notice.
            ->groupBy(fn (BloodUnit $member): string => $member->destination_bsf_id.'|'.$member->batch_id)
            ->each(function (Collection $units) use ($attemptId): void {
                $destination = BsfVerified::query()->where('bsf_id', $units->first()->destination_bsf_id)->first();

                if ($destination !== null) {
                    $this->incomingReservations->notifyStored(
                        $units,
                        $destination,
                        [
                            ...($attemptId === null ? [] : ['donation_attempt_id' => $attemptId]),
                            // R4.2.10: the batch they are in, so the notice can open it.
                            ...($units->first()->batch_id === null ? [] : ['blood_batch_id' => $units->first()->batch_id]),
                        ],
                    );
                }
            });
    }

    /**
     * R4.2.10: after a failed result, a batch that has no unit left ends. The facility is not told: it hears of a donation's
     * units only when they are stored (R4.2.4), and these never were.
     *
     * @param  list<array{unit: BloodUnit, batch: ?string}>  $setAside
     */
    private function releaseSetAside(array $setAside, BsfStaffAccount $actor): void
    {
        collect($setAside)->pluck('batch')->filter()->unique()->each(
            fn (string $batchId) => app(BatchMembership::class)->unitLeft($batchId, $actor),
        );
    }

    /**
     * R4.2.1/R4.2.4: a failed result unlinks the unit and reopens its slot, the
     * same mechanism a failed crossmatch uses.
     *
     * @param  Collection<int, BloodUnit>  $applied
     */
    private function revertLinkedSlots(Collection $applied, BsfStaffAccount $actor, Carbon $occuredAt): void
    {
        $applied
            ->filter(fn (BloodUnit $member): bool => $member->request_unit_id !== null)
            ->each(function (BloodUnit $member) use ($actor, $occuredAt): void {
                $slot = $member->requestUnit()->lockForUpdate()->first();

                if ($slot === null) {
                    return;
                }

                $request = $slot->request()->first();

                $this->matcher->unlinkSlot(
                    $slot,
                    $member,
                    // R5.2: an unverified-facility request CANCELs instead of
                    // reopening, because nothing could ever refill it.
                    $request?->from_unverified_bsf_id !== null
                        ? RequestUnitAction::DonorFailed
                        : RequestUnitAction::UnitRejected,
                    $actor,
                    'Donation screening failed.',
                    // R7.5-05: the slot row belongs to the same moment as the
                    // result that produced it.
                    occuredAt: $occuredAt,
                );

                if ($request !== null) {
                    $this->requests->recompute($request, $actor);
                }
            });
    }

    /**
     * R4.2.4: deferral_source_attempt_id points at the attempt that collected
     * the donation, so the DEFERRED entry lands on the visit the donor actually
     * attended.
     *
     * The deferral is always permanent; staff are not asked to choose.
     */
    private function recordDeferral(BloodUnit $unit, BsfStaffAccount $actor, Carbon $occuredAt): void
    {
        $attempt = DonationAttempt::query()
            ->where('collected_blood_id', $unit->root_id)
            ->first();

        if ($attempt === null) {
            return;
        }

        $severity = DeferralSeverity::Permanent;

        $donor = Donor::query()
            ->whereKey($attempt->donor_id)
            ->lockForUpdate()
            ->firstOrFail();

        $donor->applyDeferral($severity, $attempt->getKey(), $occuredAt);

        // The reason is the system's own, from the result: staff are not asked for one. B76: it never names a test, so
        // the markers (on the units) are seen only through a reveal.
        $reason = 'Failed screening.';

        // The attempt is already DONATED and ended by the time a screening
        // result exists, so this appends the entry without re-terminalizing or
        // re-opening the visit.
        $attempt->timeline()->create([
            'action' => DonationAction::Deferred,
            // What the donor row now says (the stated end date, or the later one already in force), and
            // the reason staff gave: the attempt itself ended as a donation, so this is where it is kept.
            'details' => array_filter([
                'severity' => $severity->value,
                'deferred_until' => $donor->refresh()->deferred_until?->toDateString(),
                'reason' => $reason,
            ]),
            'recorded_by' => $actor->getKey(),
            'occured_at' => $occuredAt,
        ]);

        // R5.3-EX15's DEFERRED trigger, reached through the third and last
        // writer of that entry. A deferral arriving from a later screening
        // result changes this donor's eligibility exactly as an in-visit one
        // does, so it sweeps the same rows - and, like every DEFERRED trigger,
        // with no drive exception.
        $this->sweeper->afterDeferral($donor->fresh());
    }

    /**
     * B167: the donation's units are all gone (expired and held for discard, discarded, or never made because it yielded no
     * components), or the whole-blood unit alone is left, so no unit waits for the result. It is still recorded, on the
     * donation: the five markers and who screened it and when are written on every unit of it, a confirmed-closed one
     * included, and a reactive result defers the donor as ever. It is a record only: no unit is stored, revived, linked or
     * unlinked, and the units are not given another blood type. The donor's record follows the type found unless a more
     * recent result is on record.
     *
     * A donation takes its result once: one that already has it, one still being processed, and a donation that was not made
     * here are refused.
     *
     * @param  Collection<int, BloodUnit>  $all  every unit of the donation, confirmed-closed ones included
     * @param  array<string, mixed>  $validated
     * @return Collection<int, BloodUnit>
     */
    private function recordWithoutWaitingUnits(Collection $all, BloodUnit $unit, array $validated, BsfStaffAccount $actor, ?Carbon $stated, Carbon $recordedAt): Collection
    {
        $root = $all->firstWhere('serial_number', $unit->root_id);
        $attempt = DonationAttempt::query()->where('collected_blood_id', $unit->root_id)->first();

        if (
            $root === null
            || $attempt === null
            || $root->final_screened_at !== null
            || ! in_array($root->status, [BloodUnitStatus::ProcessedToComponent, BloodUnitStatus::ToDiscard, BloodUnitStatus::Discarded], true)
        ) {
            throw ValidationException::withMessages([
                'status' => 'No unit of this donation is awaiting its screening result.',
            ]);
        }

        $at = $stated ?? $recordedAt;

        if ($at->gt($recordedAt)) {
            throw ValidationException::withMessages(['occurred_at' => 'That time is in the future.']);
        }

        // The units' later steps (their expiry, their disposal) do not hold the time: the result is when it was found.
        if ($at->lt($root->collection->copy()->startOfMinute())) {
            throw ValidationException::withMessages(['occurred_at' => 'The result cannot be from before the donation was collected.']);
        }

        $passed = $validated['result'] === 'PASSED';
        $reactive = isset($validated['reactive']) ? array_values($validated['reactive']) : null;
        $action = $passed ? BloodUnitAction::PassedScreening : BloodUnitAction::FailedScreening;
        $attributes = $this->screeningAttributes($passed, $actor, $at, $reactive);

        $applied = $all->map(function (BloodUnit $member) use ($action, $actor, $attributes, $passed, $validated, $at): BloodUnit {
            // The status never moves here: a pass is not a way back into stock. A unit whose status takes no screening entry
            // (a confirmed-closed one) is written as it is, with no entry of its own.
            if ($this->lifecycle->nextStatus($action, $member->status) === null) {
                $member->forceFill([
                    ...$attributes,
                    'updated_at' => now(),
                    'updated_by' => $actor->getKey(),
                    'version' => $member->version + 1,
                ])->save();

                return $member;
            }

            return $this->lifecycle->record(
                $member,
                $action,
                $actor,
                attributes: $attributes,
                description: ($passed ? 'Donation screening passed' : 'Donation screening failed').', recorded after the units were no longer waiting for it.',
                notes: $validated['notes'] ?? null,
                occuredAt: $at,
            );
        });

        if (($validated['blood_group'] ?? null) !== null) {
            $donor = Donor::query()->whereKey($attempt->donor_id)->lockForUpdate()->first();

            if ($donor !== null) {
                $this->bloodTypes->followLateResult(
                    $donor,
                    substr($validated['blood_group'], 0, -1),
                    str_ends_with($validated['blood_group'], '+') ? 'POSITIVE' : 'NEGATIVE',
                    $at,
                    $actor,
                    $attempt,
                );
            }
        }

        if (! $passed) {
            $this->recordDeferral($unit, $actor, $at);
        }

        return $applied;
    }

    /**
     * B167: units linked to a request of another blood type than the one just confirmed are unlinked and their slots reopened, by
     * the mechanism a failed result uses. The units are read again after, so what follows sees them unlinked.
     *
     * @param  Collection<int, BloodUnit>  $applied
     * @return Collection<int, BloodUnit>
     */
    private function unlinkMismatched(Collection $applied, string $to, BsfStaffAccount $actor, Carbon $occuredAt): Collection
    {
        return $applied->map(function (BloodUnit $member) use ($to, $actor, $occuredAt): BloodUnit {
            if ($member->request_unit_id === null) {
                return $member;
            }

            $slot = $member->requestUnit()->lockForUpdate()->first();
            $request = $slot?->request()->first();

            if ($slot === null || $request === null || $this->group((string) $request->blood_type, (string) $request->rh_factor) === $to) {
                return $member;
            }

            $this->matcher->unlinkSlot(
                $slot,
                $member,
                $request->from_unverified_bsf_id !== null ? RequestUnitAction::DonorFailed : RequestUnitAction::UnitRejected,
                $actor,
                "The donation's blood type was found to be {$to}, not the request's ".$this->group((string) $request->blood_type, (string) $request->rh_factor).'.',
                occuredAt: $occuredAt,
            );
            $this->requests->recompute($request, $actor);

            return $member->refresh();
        });
    }

    private function group(string $type, string $rhFactor): string
    {
        return $type.($rhFactor === 'POSITIVE' ? '+' : '-');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{result: string, notes: ?string, blood_group?: ?string}
     */
    private function validate(array $data): array
    {
        $validator = Validator::make($data, [
            'result' => ['required', 'in:PASSED,FAILED'],
            // The tests staff ticked as reactive: none for a pass, at least one for a fail.
            'reactive' => ['nullable', 'array'],
            'reactive.*' => ['in:'.implode(',', array_column(ScreeningMarker::cases(), 'value'))],
            // B167: the blood type found, as one of the eight ("O+"); none sent leaves the donation's type as it is.
            'blood_group' => ['nullable', 'regex:/^((AB|A|B|O)[+-]|NONE)$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $validator->after(function ($validator) use ($data): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (isset($data['reactive'])) {
                $ticked = count($data['reactive']) > 0;

                if (($data['result'] ?? null) === 'PASSED' && $ticked) {
                    $validator->errors()->add('reactive', 'A passed result has no reactive test.');
                }

                if (($data['result'] ?? null) === 'FAILED' && ! $ticked) {
                    $validator->errors()->add('reactive', 'Tick the test or tests that were reactive.');
                }
            }

        });

        $validated = $validator->validate();

        // "Result not reached" (NONE) is no blood type: the donation's own stays.
        if (($validated['blood_group'] ?? null) === 'NONE') {
            $validated['blood_group'] = null;
        }

        return $validated;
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
