<?php

namespace App\Actions;

use App\Enums\BloodComponent;
use App\Enums\BloodRequestStatus;
use App\Enums\PersonnelKind;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Models\Patient;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\FacilityPersonnelDirectory;
use App\Services\PatientBloodType;
use App\Services\PatientDirectory;
use App\Support\PersonName;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R5.1: staff record a physician's request for a specific patient.
 *
 * A request is born private. `published_at` stays NULL, and it is settable
 * exactly once, only while the request is PENDING and not on behalf of an
 * unverified facility (PublishBloodRequestAction) - this action never touches
 * either field.
 *
 * Every request is patient-directed (R5.1 rejects a non-patient-directed
 * category outright), so the patient name fields are required here, and general
 * inventory scarcity has no request-shaped representation in this system at
 * all. R5.4's facility labels are the only way scarcity is expressed.
 *
 * The ask is one entry per component with a quantity, and each entry becomes
 * that many `blood_request_units` rows, because a slot is the unit of
 * fulfilment (R5.2): a request may ask for three whole-blood units and two
 * packed red cells, and each of those five is tracked, linked, crossmatched,
 * and issued on its own.
 */
class CreateBloodRequestAction
{
    public function __construct(
        private readonly BloodRequestVisibility $visibility,
        private readonly FacilityPersonnelDirectory $personnel,
        private readonly PatientDirectory $patients,
        private readonly PatientBloodType $bloodTypes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  int|null  $fromUnverifiedBsfId  set only for a request on behalf of an
     *                                         unverified facility's patient, which R5.2
     *                                         makes exclusive to the one donation or
     *                                         earmark that creates it. A named argument
     *                                         rather than a form field, so the ordinary
     *                                         "record a blood request" screen cannot
     *                                         become a third creation path.
     * @param  bool  $mirrorsPaper  a paper request made by a donation is one whole-blood slot, or one slot per processed
     *                              component (R5.2); the batch that fills a paper request from stored units passes
     *                              false, since it asks for as many units of the blood type as the facility has
     */
    public function handle(
        array $data,
        BsfStaffAccount $actor,
        ?int $fromUnverifiedBsfId = null,
        bool $mirrorsPaper = true,
    ): BloodRequest {
        if (! $this->visibility->actsOnRequests($actor)) {
            throw new AuthorizationException('Only active staff of an active verified facility can record a blood request.');
        }

        $validated = $this->validate($data, $fromUnverifiedBsfId, $mirrorsPaper);

        return DB::transaction(function () use ($validated, $actor, $fromUnverifiedBsfId): BloodRequest {
            $this->assertUnverifiedFacilityExists($fromUnverifiedBsfId);

            // R5.6: a facility's own request is for a patient on its list, and a patient has one blood type: another type waits until the
            // patient's open request is cancelled. A paper request's patient is only typed.
            $patient = $fromUnverifiedBsfId === null
                ? $this->patients->resolve($actor->bsf_verified_id, $validated['patient'], $actor, 'patient')
                : null;

            if ($patient !== null) {
                $this->bloodTypes->assertAllowed($patient, $validated['blood_type'], $validated['rh_factor']);
            }

            $request = BloodRequest::create([
                ...$this->physician($validated['physician'], $actor, $fromUnverifiedBsfId !== null),
                ...$this->patient($validated, $patient),
                'id' => (string) Str::uuid(),
                'is_emergency' => (bool) ($validated['is_emergency'] ?? false),
                // R5.1: blood_requests.status is derived from its slots, never
                // directly staff-set. PENDING is what a set of freshly created
                // PENDING slots implies; from here on the recomputer owns it.
                'status' => BloodRequestStatus::Pending,
                'blood_type' => $validated['blood_type'],
                'rh_factor' => $validated['rh_factor'],
                'published_at' => null,
                'published_by' => null,
                // R5.1-TAC7: non-null means the request is on behalf of an
                // unverified facility's patient. R5.2 makes such a request
                // permanently unpublished and exclusive to the one donation or
                // earmark that created it.
                'from_unverified_bsf_id' => $fromUnverifiedBsfId,
                // R5.1: a denormalized copy of requested_by's own facility,
                // app-enforced and never independently editable. Taken from the
                // actor rather than the form so the two can never disagree.
                'from_verified_bsf_id' => $actor->bsf_verified_id,
                'requested_by' => $actor->getKey(),
                'requested_at' => now(),
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
                'version' => 1,
            ]);

            foreach ($this->flattenSlots($validated['slots']) as $component => $quantity) {
                for ($slot = 0; $slot < $quantity; $slot++) {
                    $this->createSlot($request, $component, $actor);
                }
            }

            // The patient's blood type is the type of their latest request.
            if ($patient !== null) {
                $this->bloodTypes->set($patient, $validated['blood_type'], $validated['rh_factor']);
            }

            return $request->refresh();
        });
    }

    /**
     * R5.1: the physician who ordered the request. For a facility's own request it is a physician on that facility's
     * list, chosen or added there (R3.8): the column keeps the name as the list holds it and the twin column points
     * at the person. For a paper request it is only typed, since the physician belongs to the
     * outside facility and is not that facility's, or this one's, personnel.
     *
     * @return array{physician: string, physician_personnel_id: int|null}
     */
    private function physician(int|string $choice, BsfStaffAccount $actor, bool $paper): array
    {
        if ($paper) {
            return ['physician' => (string) PersonName::normalize((string) $choice), 'physician_personnel_id' => null];
        }

        $person = $this->personnel->resolve($actor->bsf_verified_id, $choice, $actor, 'physician', PersonnelKind::Physician);

        return ['physician' => $person->name, 'physician_personnel_id' => $person->getKey()];
    }

    /**
     * R5.1, R5.6: the patient. For a facility's own request it is a patient on that facility's list, chosen or added there: the
     * column keeps the name as the list holds it and the twin column points at the patient. For a paper request it is only typed,
     * since the patient belongs to the outside facility and is not on this facility's list.
     *
     * @param  array<string, mixed>  $validated
     * @return array{patient_name: string, patient_id: int|null}
     */
    private function patient(array $validated, ?Patient $patient): array
    {
        if ($patient === null) {
            return ['patient_name' => (string) PersonName::normalize((string) $validated['patient_name']), 'patient_id' => null];
        }

        return ['patient_name' => $patient->name, 'patient_id' => $patient->getKey()];
    }

    /**
     * R5.2: a slot is created with its component set and status PENDING, with
     * no linked unit yet, and its own REQUEST_MADE timeline entry. That entry
     * is the slot's creation fact, and the one point where its status is not
     * derived from an event in another table, because there is no such event
     * yet.
     */
    private function createSlot(BloodRequest $request, string $component, BsfStaffAccount $actor): void
    {
        $slot = $request->units()->create([
            'component' => $component,
            'status' => RequestUnitStatus::Pending,
            'handling_bsf_verified_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'version' => 1,
        ]);

        $slot->timeline()->create([
            'action' => RequestUnitAction::RequestMade,
            'recorded_by' => $actor->getKey(),
            'description' => sprintf('%s requested.', $component),
            'occured_at' => now(),
        ]);
    }

    /**
     * Collapse the form's rows into a component => total map, so a request that
     * asks for packed red cells on two lines gets four slots rather than two.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function flattenSlots(array $rows): array
    {
        $slots = [];

        foreach ($rows as $row) {
            $component = (string) $row['component'];
            $slots[$component] = ($slots[$component] ?? 0) + (int) $row['quantity'];
        }

        return $slots;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validate(array $data, ?int $fromUnverifiedBsfId = null, bool $mirrorsPaper = true): array
    {
        $validator = Validator::make($data, [
            // A physician of the facility's own list, chosen (its id), or, for a paper request, the name typed.
            'physician' => ['required', 'max:255'],
            // A patient of the facility's own list, chosen (its id) or added, or, for a paper request, the name typed.
            ...($fromUnverifiedBsfId === null ? ['patient' => ['required']] : ['patient_name' => ['required', 'string', 'max:255']]),
            'blood_type' => ['required', 'in:A,B,AB,O'],
            'rh_factor' => ['required', 'in:POSITIVE,NEGATIVE'],
            'is_emergency' => ['nullable', 'boolean'],
            'slots' => ['required', 'array', 'min:1'],
            'slots.*.component' => ['required', 'in:WHOLE_BLOOD,PACKED_RBC,PLATELETS,FRESH_FROZEN_PLASMA'],
            'slots.*.quantity' => ['required', 'integer', 'between:1,99'],
        ]);

        $validator->after(function ($validator) use ($data, $fromUnverifiedBsfId, $mirrorsPaper): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // R5.2: a paper request mirrors the paper - one WHOLE_BLOOD slot, or one slot per processed component it
            // needs (so at most three) - because one donation is collected as one or the other and a slot it cannot
            // match is cancelled. Enforced here, where such a request is made, for every caller.
            if ($mirrorsPaper && $fromUnverifiedBsfId !== null && ! $this->isPaperShape($data['slots'] ?? [])) {
                $validator->errors()->add(
                    'slots',
                    'An unverified facility\'s paper request is one whole-blood unit, or one unit of each processed component it needs.',
                );
            }
        });

        $validated = $validator->validate();

        $validated['is_emergency'] = (bool) ($validated['is_emergency'] ?? false);

        return $validated;
    }

    /**
     * Resolved inside the transaction, so a deleted `bsf_unverified` row fails
     * the whole creation rather than leaving a request pointing at nothing.
     */
    private function assertUnverifiedFacilityExists(?int $fromUnverifiedBsfId): void
    {
        if ($fromUnverifiedBsfId === null) {
            return;
        }

        // A facility that has since been verified is no longer an unverified one (R3.2).
        if (! BsfUnverified::query()->whereKey($fromUnverifiedBsfId)->notPromoted()->exists()) {
            throw ValidationException::withMessages([
                'from_unverified_bsf_id' => 'The unverified facility for this request no longer exists.',
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function isPaperShape(array $rows): bool
    {
        $components = array_map(fn (array $row): string => (string) $row['component'], $rows);

        if (array_filter($rows, fn (array $row): bool => (int) $row['quantity'] !== 1) !== []) {
            return false;
        }

        if (count($components) !== count(array_unique($components))) {
            return false;
        }

        return ! in_array(BloodComponent::WholeBlood->value, $components, true) || count($components) === 1;
    }
}
