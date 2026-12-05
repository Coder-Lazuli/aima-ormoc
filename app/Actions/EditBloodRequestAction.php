<?php

namespace App\Actions;

use App\Enums\PersonnelKind;
use App\Enums\RequestUnitAction;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Models\Patient;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodRequests\RequestActionReasons;
use App\Services\FacilityPersonnelDirectory;
use App\Services\PatientBloodType;
use App\Services\PatientDirectory;
use App\Support\PersonName;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R2.7, R5.1, R5.6 (drafted, B175): staff edit a request they made: the physician, the patient, the blood type and the emergency flag.
 *
 * Each key of `$data` is applied when it is given and left alone when it is not, and only a change is written, so a form that
 * sends everything back changes only what staff touched. One save is one transaction and one version bump, and the history gets one entry
 * for each kind of change (the patient or physician, the blood type, the emergency flag), saying that it happened and never what it was
 * (B68). The slots are not edited here; they are the Requested units tab's.
 *
 * The rules each part had when it was an action of its own are kept: the patient and physician can be corrected whatever the request's
 * state, even a closed one or a paper one (the patient's right to correction, RA 10173); the emergency flag is the facility's own
 * request's and not a closed one's, and changes nothing about how it is filled (R6.2); a patient has one blood type (R5.6), so a request
 * does not move onto a patient who has another type open; and the blood type changes only while nothing was done about the request
 * ({@see RequestActionReasons::bloodType()}), never a paper request's, whose type belongs to its donation.
 */
class EditBloodRequestAction
{
    public function __construct(
        private readonly BloodRequestVisibility $visibility,
        private readonly FacilityPersonnelDirectory $personnel,
        private readonly PatientDirectory $patients,
        private readonly PatientBloodType $bloodTypes,
    ) {}

    /**
     * @param  array{patient?: mixed, patient_name?: mixed, physician?: mixed, blood_type?: mixed, rh_factor?: mixed, is_emergency?: mixed}  $data  `patient` for the facility's own request, `patient_name` typed for a paper request
     *
     * @throws AuthorizationException when the actor is not staff of the facility administering this request
     */
    public function handle(BloodRequest $request, BsfStaffAccount $actor, array $data, ?int $baseVersion = null): BloodRequest
    {
        return DB::transaction(function () use ($request, $actor, $data, $baseVersion): BloodRequest {
            $request = BloodRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->visibility->actsOnRequests($actor) || ! $this->visibility->isOwnFacility($request, $actor)) {
                throw new AuthorizationException('Only the facility administering this request can edit it.');
            }

            if ($baseVersion !== null && (int) $baseVersion !== (int) $request->version) {
                throw ValidationException::withMessages([
                    'version' => 'This request was modified by another user. Please refresh and try again.',
                ]);
            }

            $before = $request->patient_id;
            $who = $this->changed($request, [...$this->patient($request, $actor, $data), ...$this->physician($request, $actor, $data)]);
            $type = $this->bloodType($request, $data);
            $emergency = $this->emergency($request, $data);

            if ($who === [] && $type === [] && $emergency === []) {
                return $request;
            }

            // R5.6: a patient has one blood type. An open request does not move onto a patient who has another type open, and does
            // not take another type while the patient has other requests open of the old one.
            $patientId = (int) ($who['patient_id'] ?? $request->patient_id);
            $moved = $patientId !== (int) $before;

            if ($request->from_unverified_bsf_id === null && $patientId > 0 && $request->status->isOngoing() && ($moved || $type !== [])) {
                $this->bloodTypes->assertAllowed(
                    Patient::query()->findOrFail($patientId),
                    (string) ($type['blood_type'] ?? $request->blood_type),
                    (string) ($type['rh_factor'] ?? $request->rh_factor),
                    $moved ? 'patient' : 'blood_type',
                    (string) $request->getKey(),
                );
            }

            $request->update([
                ...$who,
                ...$type,
                ...$emergency,
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
                'version' => $request->version + 1,
            ]);

            // The patients' blood types follow their latest requests, so both are read again.
            if ($who !== [] || $type !== []) {
                foreach (array_unique(array_filter([$before, $request->patient_id])) as $id) {
                    $this->bloodTypes->refresh(Patient::query()->findOrFail($id));
                }
            }

            // B68: the history says it happened, never what the name or the type was or became.
            foreach ($this->entries($who, $type, $emergency, $request) as [$action, $description]) {
                $request->timeline()->create([
                    'action' => $action,
                    'recorded_by' => $actor->getKey(),
                    'description' => $description,
                    'occured_at' => now(),
                ]);
            }

            return $request;
        });
    }

    /**
     * R5.6: the patient, when the edit names one. A facility's own request is for a patient on its list, chosen or added there;
     * a paper request's patient is only typed.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function patient(BloodRequest $request, BsfStaffAccount $actor, array $data): array
    {
        if ($request->from_unverified_bsf_id !== null) {
            if (! array_key_exists('patient_name', $data)) {
                return [];
            }

            $name = (string) PersonName::normalize((string) $data['patient_name']);

            if ($name === '') {
                throw ValidationException::withMessages(['patient_name' => 'Give the name of the patient.']);
            }

            return ['patient_name' => $name];
        }

        if (! array_key_exists('patient', $data)) {
            return [];
        }

        $patient = $this->patients->resolve($actor->bsf_verified_id, $data['patient'], $actor, 'patient');

        return ['patient_id' => $patient->getKey(), 'patient_name' => $patient->name];
    }

    /**
     * R5.1: the physician, when the edit names one. As when the request was made, it is a person on the facility's personnel list
     * for the facility's own request and only typed text for a paper request.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function physician(BloodRequest $request, BsfStaffAccount $actor, array $data): array
    {
        if (! array_key_exists('physician', $data)) {
            return [];
        }

        if ($request->from_unverified_bsf_id !== null) {
            $name = (string) PersonName::normalize((string) $data['physician']);

            if ($name === '') {
                throw ValidationException::withMessages(['physician' => 'Give the name of the physician.']);
            }

            return ['physician' => $name, 'physician_personnel_id' => null];
        }

        $person = $this->personnel->resolve($actor->bsf_verified_id, $data['physician'], $actor, 'physician', PersonnelKind::Physician);

        return ['physician' => $person->name, 'physician_personnel_id' => $person->getKey()];
    }

    /**
     * R5.1 (B175): the blood type, when the edit gives a different one than the request has.
     *
     * @param  array<string, mixed>  $data
     * @return array{blood_type?: string, rh_factor?: string}
     */
    private function bloodType(BloodRequest $request, array $data): array
    {
        if (! array_key_exists('blood_type', $data)) {
            return [];
        }

        $type = (string) $data['blood_type'];
        $rh = (string) ($data['rh_factor'] ?? '');

        if (! in_array($type, ['A', 'B', 'AB', 'O'], true) || ! in_array($rh, ['POSITIVE', 'NEGATIVE'], true)) {
            throw ValidationException::withMessages(['blood_type' => 'Choose a blood type.']);
        }

        if ($type === $request->blood_type && $rh === $request->rh_factor) {
            return [];
        }

        if ($request->from_unverified_bsf_id !== null) {
            throw ValidationException::withMessages(['blood_type' => 'A paper request\'s blood type belongs to the donation it was made for.']);
        }

        $reason = RequestActionReasons::bloodType($request);

        if ($reason !== null) {
            throw ValidationException::withMessages(['blood_type' => $reason]);
        }

        return ['blood_type' => $type, 'rh_factor' => $rh];
    }

    /**
     * R6.2: the emergency flag, when the edit gives a different one than the request has. A presentation flag of the facility's own
     * request, so a paper request has none and a closed one's cannot change.
     *
     * @param  array<string, mixed>  $data
     * @return array{is_emergency?: bool}
     */
    private function emergency(BloodRequest $request, array $data): array
    {
        if (! array_key_exists('is_emergency', $data) || (bool) $data['is_emergency'] === (bool) $request->is_emergency) {
            return [];
        }

        if ($request->from_unverified_bsf_id !== null) {
            throw new AuthorizationException('A paper request is on no list, so it has no emergency flag.');
        }

        if (RequestActionReasons::emergency($request) !== null) {
            throw ValidationException::withMessages([
                'is_emergency' => 'A request that is done or cancelled is no longer waiting for units, so its emergency flag cannot be changed.',
            ]);
        }

        return ['is_emergency' => (bool) $data['is_emergency']];
    }

    /**
     * Only what differs from the request's own values.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function changed(BloodRequest $request, array $fields): array
    {
        $differs = array_filter($fields, fn (mixed $value, string $field): bool => (string) $request->{$field} !== (string) $value, ARRAY_FILTER_USE_BOTH);

        return $differs === [] ? [] : $fields;
    }

    /**
     * @param  array<string, mixed>  $who
     * @param  array<string, mixed>  $type
     * @param  array<string, mixed>  $emergency
     * @return list<array{0: RequestUnitAction, 1: string}>
     */
    private function entries(array $who, array $type, array $emergency, BloodRequest $request): array
    {
        return [
            ...($who === [] ? [] : [[RequestUnitAction::PatientCorrected, 'Patient details corrected.']]),
            ...($type === [] ? [] : [[RequestUnitAction::BloodTypeChanged, 'Blood type changed.']]),
            ...($emergency === [] ? [] : [$request->is_emergency
                ? [RequestUnitAction::EmergencyMarked, 'Marked as an emergency.']
                : [RequestUnitAction::EmergencyCleared, 'Emergency cleared.']]),
        ];
    }
}
