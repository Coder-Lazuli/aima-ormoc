<?php

namespace App\Services;

use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Models\BloodRequest;
use App\Models\Patient;
use App\Support\ShortCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.6 (drafted, B174): a patient has one blood type, the type of the latest request that names them.
 *
 * A request of another type is not taken while one of the patient's requests is still open (pending, with units assigned or on site):
 * staff cancel that one first, so a patient is never open for two types at once. With none open, the new request's type is the
 * patient's from then on, whatever the last was, so a request made in error does not hold a patient to its type.
 *
 * The type is a convenience for the request form and the crossmatch lists; the requests still carry what was asked for, and a request
 * of the facility's own is the only thing that sets it (a paper request's patient is only typed).
 */
final class PatientBloodType
{
    /** The patient's open request of another blood type than this one, the oldest first, or null when there is none. */
    public function conflicting(Patient $patient, string $type, string $rh, ?string $exceptRequestId = null): ?BloodRequest
    {
        return BloodRequest::query()
            ->where('patient_id', $patient->getKey())
            ->whereNotIn('status', ['DONE', 'CANCELLED'])
            ->when($exceptRequestId !== null, fn ($requests) => $requests->where('id', '!=', $exceptRequestId))
            ->where(fn ($other) => $other->where('blood_type', '!=', $type)->orWhere('rh_factor', '!=', $rh))
            ->orderBy('requested_at')
            ->first();
    }

    /**
     * What refuses a request of this type for the patient, or null when none does: the open request of another type, named. Only reads,
     * so a form can ask when a step is passed; the submit asks again, holding the patient (assertAllowed).
     */
    public function refusal(Patient $patient, string $type, string $rh, ?string $exceptRequestId = null): ?string
    {
        $open = $this->conflicting($patient, $type, $rh, $exceptRequestId);

        return $open === null ? null : sprintf(
            '%s has an open request for %s (%s). Cancel it before requesting another blood type.',
            $patient->name,
            BloodRequestDisplay::bloodType($open),
            ShortCode::of((string) $open->getKey()),
        );
    }

    /**
     * Refuses a request of this type for the patient while one of another type is open, naming that request.
     *
     * @throws ValidationException
     */
    public function assertAllowed(Patient $patient, string $type, string $rh, string $field = 'blood_type', ?string $exceptRequestId = null): void
    {
        // Held, so two requests made at once for one patient cannot both pass.
        Patient::query()->whereKey($patient->getKey())->lockForUpdate()->first();

        if (($message = $this->refusal($patient, $type, $rh, $exceptRequestId)) !== null) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    /** The blood type of a request just made for the patient, which is their latest by definition. */
    public function set(Patient $patient, string $type, string $rh): void
    {
        // The query builder, so a list entry's version (its optimistic lock) is not moved by a request being made.
        DB::table('patients')->where('id', $patient->getKey())->update(['blood_type' => $type, 'rh_factor' => $rh]);
    }

    /** The patient's blood type is that of their latest request (by when it was made); unchanged when they have none. */
    public function refresh(Patient $patient): void
    {
        $latest = BloodRequest::query()
            ->where('patient_id', $patient->getKey())
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->first(['blood_type', 'rh_factor']);

        if ($latest === null) {
            return;
        }

        // The query builder, so a list entry's version (its optimistic lock) is not moved by a request being made.
        DB::table('patients')->where('id', $patient->getKey())->update(['blood_type' => $latest->blood_type, 'rh_factor' => $latest->rh_factor]);
    }
}
