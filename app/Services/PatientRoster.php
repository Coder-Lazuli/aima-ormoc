<?php

namespace App\Services;

use App\Enums\BsfStaffRole;
use App\Models\BsfStaffAccount;
use App\Models\Patient;
use App\Support\ActorRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.6 (drafted, B166): an administrator's care of the facility's patient list: correct a patient's name, sex or birthdate, fold a
 * duplicate into the right patient, block a patient from new requests and unblock them.
 *
 * Nobody is deleted by being blocked: requests name them, and a request keeps its patient for its retention period. Only a merged
 * duplicate's row is deleted, after every request has been moved to the patient it was merged into.
 *
 * Every change is one `audits` entry, since this is facility administration. The entry says what happened and which facts changed,
 * never the facts themselves: patients are not an audits subject by name (R2.7).
 */
final class PatientRoster
{
    public function __construct(private readonly AuditService $audits, private readonly PatientDirectory $directory) {}

    /**
     * Correct a patient's facts, on the list and on every request that names them.
     *
     * @param  array<string, mixed>  $identity  last_name, first_name, middle_name, suffix, sex, birthdate
     */
    public function update(Patient $patient, array $identity, BsfStaffAccount $actor, ?int $baseVersion = null): Patient
    {
        return DB::transaction(function () use ($patient, $identity, $actor, $baseVersion): Patient {
            $patient = $this->lock($patient, $actor, $baseVersion);
            $facts = $this->directory->factsOf($identity, 'last_name');

            $taken = Patient::query()
                ->forFacility($patient->bsf_verified_id)
                ->where('identity_key', Patient::keyFor($facts['last_name'], $facts['first_name'], $facts['middle_name'], $facts['suffix'], $facts['sex'], $facts['birthdate']))
                ->whereKeyNot($patient->getKey())
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages(['last_name' => 'Another patient on the list is already this person. Merge the two instead.']);
            }

            $before = $patient->only(['last_name', 'first_name', 'middle_name', 'suffix', 'sex']) + ['birthdate' => $patient->birthdate->toDateString()];

            $patient->fill($facts);

            if (! $patient->isDirty()) {
                return $patient;
            }

            $changed = array_keys(array_filter($before, fn ($old, string $field): bool => (string) $old !== (string) ($facts[$field] ?? ''), ARRAY_FILTER_USE_BOTH));

            $patient->version = $patient->version + 1;
            $patient->save();

            $this->carryNameToRequests($patient);

            $this->audit('PATIENT_UPDATED', $patient, $actor, 'A patient\'s details were corrected.', ['fields' => $changed]);

            return $patient->refresh();
        });
    }

    /** Stop the patient being offered or accepted for a new request. Their requests are kept. */
    public function block(Patient $patient, BsfStaffAccount $actor, ?int $baseVersion = null): Patient
    {
        return DB::transaction(function () use ($patient, $actor, $baseVersion): Patient {
            $patient = $this->lock($patient, $actor, $baseVersion);

            if ($patient->isBlocked()) {
                return $patient;
            }

            $patient->update(['blocked_at' => now(), 'version' => $patient->version + 1]);

            $this->audit('PATIENT_BLOCKED', $patient, $actor, 'A patient was blocked on the facility\'s list.');

            return $patient->refresh();
        });
    }

    public function unblock(Patient $patient, BsfStaffAccount $actor, ?int $baseVersion = null): Patient
    {
        return DB::transaction(function () use ($patient, $actor, $baseVersion): Patient {
            $patient = $this->lock($patient, $actor, $baseVersion);

            if (! $patient->isBlocked()) {
                return $patient;
            }

            $patient->update(['blocked_at' => null, 'version' => $patient->version + 1]);

            $this->audit('PATIENT_UNBLOCKED', $patient, $actor, 'A patient was unblocked on the facility\'s list.');

            return $patient->refresh();
        });
    }

    /**
     * Fold a duplicate into the patient it really is. Every request that named the duplicate now names the patient, under the
     * patient's name, and the duplicate's row is deleted. Two entries that differ in sex or birthdate are two people until staff say
     * otherwise, so the merge asks for that to be confirmed.
     */
    public function merge(Patient $duplicate, Patient $into, BsfStaffAccount $actor, ?int $baseVersion = null, bool $confirmDifferences = false): Patient
    {
        return DB::transaction(function () use ($duplicate, $into, $actor, $baseVersion, $confirmDifferences): Patient {
            $duplicate = $this->lock($duplicate, $actor, $baseVersion);
            $into = $this->lock($into, $actor);

            if ($duplicate->is($into)) {
                throw ValidationException::withMessages(['into' => 'Choose a different patient to merge into.']);
            }

            if ((int) $duplicate->bsf_verified_id !== (int) $into->bsf_verified_id) {
                throw new AuthorizationException('Only patients of the same facility can be merged.');
            }

            if ($into->isBlocked()) {
                throw ValidationException::withMessages(['into' => 'Choose a patient who is not blocked.']);
            }

            $differs = $duplicate->sex !== $into->sex || ! $duplicate->birthdate->isSameDay($into->birthdate);

            if ($differs && ! $confirmDifferences) {
                throw ValidationException::withMessages(['into' => 'These two have a different sex or birthdate. Confirm they are the same person to merge them.']);
            }

            // R5.6: a patient has one blood type, so two entries that are each open for a different type cannot become one.
            $openTypes = DB::table('blood_requests')
                ->whereIn('patient_id', [$duplicate->getKey(), $into->getKey()])
                ->whereNotIn('status', ['DONE', 'CANCELLED'])
                ->selectRaw("concat(blood_type, '|', rh_factor) as type")
                ->distinct()
                ->pluck('type');

            if ($openTypes->count() > 1) {
                throw ValidationException::withMessages(['into' => 'Both have open blood requests, of different blood types. Cancel one of them before merging.']);
            }

            // R4.2.5: crossmatch results follow the patient. Two entries with opposite results for the same unit (a pass for one, a
            // failure for the other) are refused outright rather than guessed at: merging would turn a pass into a failure, or the other
            // way, for requests already linked or issued.
            $conflicting = DB::table('blood_unit_timeline as kept')
                ->join('blood_unit_timeline as other', 'other.blood_id', '=', 'kept.blood_id')
                ->where('kept.patient_id', $into->getKey())
                ->where('other.patient_id', $duplicate->getKey())
                ->whereIn('kept.action', ['PASSED_CROSSMATCHING', 'FAILED_CROSSMATCHING'])
                ->whereIn('other.action', ['PASSED_CROSSMATCHING', 'FAILED_CROSSMATCHING'])
                ->whereColumn('kept.action', '!=', 'other.action')
                ->whereNull('kept.voided_at')
                ->whereNull('other.voided_at')
                ->exists();

            if ($conflicting) {
                throw ValidationException::withMessages(['into' => 'These two have conflicting crossmatch results for the same unit, so they cannot be merged.']);
            }

            // The query builder, so a request's `updated_at`, which its patient-data retention counts from, is not moved by a list correction.
            $moved = DB::table('blood_requests')
                ->where('patient_id', $duplicate->getKey())
                ->update(['patient_id' => $into->getKey(), 'patient_name' => $into->name]);

            // The crossmatch results the duplicate has are the kept patient's now.
            $crossmatches = DB::table('blood_unit_timeline')->where('patient_id', $duplicate->getKey())->update(['patient_id' => $into->getKey()]);

            $duplicate->delete();

            // The kept patient's blood type is that of their latest request, the duplicate's included now.
            app(PatientBloodType::class)->refresh($into);

            $this->audit('PATIENT_MERGED', $into, $actor, 'Two entries of the facility\'s patient list were merged into one patient.', ['requests_moved' => $moved, 'crossmatches_moved' => $crossmatches, 'differing_facts_confirmed' => $differs]);

            return $into->refresh();
        });
    }

    /**
     * The patient, locked, after the actor is shown to be an administrator of their facility and the entry is shown to be as the
     * actor saw it (when they say which version that was).
     */
    private function lock(Patient $patient, BsfStaffAccount $actor, ?int $baseVersion = null): Patient
    {
        if (
            ! $actor->isActive()
            || $actor->role !== BsfStaffRole::Administrator->value
            || (int) $actor->bsf_verified_id !== (int) $patient->bsf_verified_id
        ) {
            throw new AuthorizationException('Only an administrator of this facility can change its list of patients.');
        }

        $locked = Patient::query()->whereKey($patient->getKey())->lockForUpdate()->firstOrFail();

        if ($baseVersion !== null && (int) $baseVersion !== (int) $locked->version) {
            throw ValidationException::withMessages([
                'version' => 'This entry was changed by someone else. The list now shows its current state; check it and try again.',
            ]);
        }

        return $locked;
    }

    /** The requests show the patient under the name the list holds. */
    private function carryNameToRequests(Patient $patient): void
    {
        DB::table('blood_requests')->where('patient_id', $patient->getKey())->update(['patient_name' => $patient->name]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function audit(string $code, Patient $patient, BsfStaffAccount $actor, string $description, array $details = []): void
    {
        $this->audits->record(
            code: $code,
            subjectType: 'patients',
            subjectId: $patient->getKey(),
            description: $description,
            details: $details,
            actor: $actor->user,
            actorRole: ActorRole::forFacilityStaff($actor)->value,
        );
    }
}
