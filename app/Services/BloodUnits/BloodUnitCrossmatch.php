<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitAction;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * R4.2.5 - crossmatch results are facts about a (unit, PATIENT) pairing, not
 * properties of the unit and not of a request.
 *
 * A unit that fails against one patient says nothing about another patient, so
 * the same unit may be crossmatched against several patients over time. A
 * request only carries the patient: a result for the patient applies to every
 * request of theirs, so a pass is reused by a later request for the same
 * patient and a failure blocks the unit for all of them. The lookups that
 * take a request id therefore read the request's patient first.
 *
 * A request with no patient on file (none of this facility's own has one) is
 * looked up by its own id, as results were before patients existed.
 */
class BloodUnitCrossmatch
{
    public function hasPassed(BloodUnit $unit, string $requestId): bool
    {
        return $this->hasResult($unit, $requestId, BloodUnitAction::PassedCrossmatching);
    }

    public function hasFailed(BloodUnit $unit, string $requestId): bool
    {
        return $this->hasResult($unit, $requestId, BloodUnitAction::FailedCrossmatching);
    }

    /**
     * Whether the unit failed against this patient, or, for a request that has none on file, against this request: for a request
     * that is not made yet, from what a form has chosen.
     */
    public function hasFailedFor(BloodUnit $unit, ?int $patientId, ?string $requestId): bool
    {
        if ($patientId === null && $requestId === null) {
            return false;
        }

        return $this->query($unit, BloodUnitAction::FailedCrossmatching)
            ->when(
                $patientId !== null,
                fn (Builder $rows): Builder => $rows->where('patient_id', $patientId),
                fn (Builder $rows): Builder => $rows->where('request_id', $requestId),
            )
            ->exists();
    }

    /** The result on file for the unit and the request's patient, whichever request it was recorded against. */
    public function hasResult(BloodUnit $unit, string $requestId, BloodUnitAction $action): bool
    {
        return $this->rowsFor($unit, $requestId, $action)->exists();
    }

    /** When that result was recorded (the time stated for it), or null when none is on file. */
    public function resultAt(BloodUnit $unit, string $requestId, BloodUnitAction $action): ?Carbon
    {
        return $this->rowsFor($unit, $requestId, $action)->orderBy('id')->first()?->occured_at;
    }

    /** The result on file for the unit and the patient, or null when it has not been crossmatched with them. */
    public function resultFor(BloodUnit $unit, int $patientId): ?BloodUnitAction
    {
        $row = BloodUnitTimeline::query()
            ->where('blood_id', $unit->getKey())
            ->whereIn('action', [BloodUnitAction::PassedCrossmatching, BloodUnitAction::FailedCrossmatching])
            ->where('patient_id', $patientId)
            ->notVoided()
            ->orderBy('id')
            ->first();

        return $row?->action;
    }

    /**
     * The patients this unit has failed crossmatching against: each can never have it linked to any request again (R4.2.5).
     *
     * @return list<int>
     */
    public function failedPatientIds(BloodUnit $unit): array
    {
        return $this->query($unit, BloodUnitAction::FailedCrossmatching)
            ->whereNotNull('patient_id')
            ->distinct()
            ->pluck('patient_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /** The patient a request is for, or null when it names none on the facility's list. */
    public function patientOf(string $requestId): ?int
    {
        $patientId = BloodRequest::query()->whereKey($requestId)->value('patient_id');

        return $patientId === null ? null : (int) $patientId;
    }

    /**
     * The unit's rows for the request's patient, or for the request itself when it names none.
     *
     * @return Builder<BloodUnitTimeline>
     */
    private function rowsFor(BloodUnit $unit, string $requestId, BloodUnitAction $action): Builder
    {
        $patientId = $this->patientOf($requestId);

        return $this->query($unit, $action)
            ->when(
                $patientId !== null,
                fn (Builder $rows): Builder => $rows->where('patient_id', $patientId),
                fn (Builder $rows): Builder => $rows->where('request_id', $requestId),
            );
    }

    /**
     * @return Builder<BloodUnitTimeline>
     */
    private function query(BloodUnit $unit, BloodUnitAction $action): Builder
    {
        return BloodUnitTimeline::query()
            ->where('blood_id', $unit->getKey())
            ->where('action', $action);
    }
}
