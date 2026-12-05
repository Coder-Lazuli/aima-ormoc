<?php

namespace App\Actions;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\Patient;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitCustody;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\CrossmatchPatientFinder;
use App\Services\Donations\BloodRequestSlotMatcher;
use App\Support\BloodUnitEventTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.5 - recording a crossmatch result.
 *
 * The result is a fact about a (unit, patient) pairing, so `patient_id` is
 * required on the row: it is what a later request for the same patient reuses
 * (a pass) or is blocked by (a failure). The row also names the request of the
 * patient's it was recorded against, for the history, and the slot when the unit
 * is linked to one.
 *
 * There is deliberately no void or correction path for these rows (App. A), so
 * a mistaken result cannot be undone, and a pairing takes one result only.
 */
class RecordCrossmatchResultAction
{
    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodUnitCustody $custody,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly BloodUnitExpiry $expiry,
        private readonly CrossmatchPatientFinder $patientsFor,
    ) {}

    public function handle(
        BloodUnit $unit,
        int|string $patientId,
        string $result,
        BsfStaffAccount $actor,
        ?string $notes = null,
        ?int $baseVersion = null,
        ?string $occurredAt = null,
    ): BloodUnit {
        $this->expiry->assertUsable($unit);

        return DB::transaction(function () use ($unit, $patientId, $result, $actor, $notes, $baseVersion, $occurredAt): BloodUnit {
            $unit = BloodUnit::query()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($unit, $baseVersion);
            $this->custody->assertHeldBy($unit, $actor);

            $validated = $this->validate(['result' => $result, 'notes' => $notes]);

            // R4.2.5: the crossmatch happens where the unit is, for one of this facility's own patients (never another
            // facility's, whose sample is not here). A paper request's patient is only typed, so is never one of them.
            $patient = ctype_digit((string) $patientId)
                ? Patient::query()->forFacility($actor->bsf_verified_id)->find((int) $patientId)
                : null;

            if ($patient === null) {
                throw ValidationException::withMessages([
                    'patient_id' => 'A crossmatch can only be recorded for a patient of the facility holding the unit.',
                ]);
            }

            if ($unit->status !== BloodUnitStatus::Stored) {
                throw ValidationException::withMessages([
                    'status' => 'Only a stored blood unit can be crossmatched.',
                ]);
            }

            // R4.2.5: not blocked, an open request of the patient the unit fits, and no result yet for this pair.
            if (($reason = $this->patientsFor->blocker($patient, $unit)) !== null) {
                throw ValidationException::withMessages(['patient_id' => $reason]);
            }

            // The request of the patient's the unit is linked to, if any, and otherwise the one it fits best: the result is
            // recorded against it for the history. A patient may have several; the result is theirs, not the request's.
            $linked = $unit->request_id === null
                ? null
                : BloodRequest::query()->whereKey($unit->request_id)->where('patient_id', $patient->getKey())->lockForUpdate()->first();
            $request = $linked ?? $this->patientsFor->requestFor($patient, $unit);

            $passed = $validated['result'] === 'PASSED';
            // Only a unit linked to one of THIS patient's requests has a slot to name, and a slot to release when the result is
            // a failure.
            $linkedSlotId = $linked !== null ? $unit->request_unit_id : null;
            // Now, or the time staff state: never in the future, never before the unit's previous event.
            $occuredAt = BloodUnitEventTime::resolve($unit, $occurredAt !== null ? Carbon::parse($occurredAt) : null, now());

            // Crossmatching never affects a unit's status or expiration - the
            // lifecycle maps both result actions to an unchanged STORED.
            $this->lifecycle->record(
                $unit,
                $passed ? BloodUnitAction::PassedCrossmatching : BloodUnitAction::FailedCrossmatching,
                $actor,
                description: sprintf(
                    'Crossmatching for blood request %s %s.',
                    $request?->getKey(),
                    $passed ? 'passed' : 'failed',
                ),
                notes: $validated['notes'] ?? null,
                occuredAt: $occuredAt,
                requestId: $request?->getKey(),
                requestUnitId: $linkedSlotId,
                patientId: (int) $patient->getKey(),
            );

            if ($passed) {
                return $unit;
            }

            // R4.2.5 allows crossmatching a unit that is not linked to a slot
            // at all, so the reservation half stands on its own and runs first,
            // exactly as it did before the two halves were shared.
            if ($request !== null) {
                $this->matcher->clearReservationHeldForThisRequest($unit, $request, $actor, $linkedSlotId, 'The crossmatch with the patient failed.', $occuredAt);
            }

            if ($linked !== null) {
                $this->revertSlot($unit, $linked, $actor, $occuredAt);
            }

            return $unit->refresh();
        }, 3);
    }

    private function revertSlot(
        BloodUnit $unit,
        BloodRequest $request,
        BsfStaffAccount $actor,
        Carbon $occuredAt,
    ): void {
        if ($unit->request_unit_id === null) {
            return;
        }

        $slot = $unit->requestUnit()->lockForUpdate()->first();

        if ($slot === null) {
            return;
        }

        $this->matcher->unlinkSlot(
            $slot,
            $unit,
            // R5.2: an unverified-facility request CANCELs rather than reopening.
            $request->from_unverified_bsf_id !== null
                ? RequestUnitAction::DonorFailed
                : RequestUnitAction::UnitRejected,
            $actor,
            'Crossmatching failed for this blood request.',
            // R7.5-05: the slot row belongs to the same moment as the result
            // that produced it.
            occuredAt: $occuredAt,
        );

        $this->requests->recompute($request, $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{result: string, notes: ?string}
     */
    private function validate(array $data): array
    {
        return Validator::make($data, [
            'result' => ['required', 'in:PASSED,FAILED'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();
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
