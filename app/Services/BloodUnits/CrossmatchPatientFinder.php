<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\Patient;
use App\Support\PersonName;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.2.5: the patients a unit can be crossmatched with, for the Record crossmatch wizard and its recording.
 *
 * A crossmatch is recorded by the facility holding the unit, for one of its own patients (never another facility's, and never a
 * patient of a paper request, who is only typed). The patient needs an open request of this facility that the unit fits: the unit's
 * own type and Rh (no chart of compatible types exists yet, B57) and a slot, not cancelled, for its component. A pair is
 * crossmatched once: a patient with a result on file for the unit cannot be chosen again, and a blocked patient cannot be chosen.
 *
 * The one rule is `blocker()`, behind the search and the recording alike, so the two cannot disagree.
 */
class CrossmatchPatientFinder
{
    /** The statuses a request can be crossmatched in: everything but Done and Cancelled. */
    private const OPEN = [BloodRequestStatus::Pending, BloodRequestStatus::UnitsAssigned, BloodRequestStatus::UnitsOnSite];

    public const SEARCH_LIMIT = 30;

    public function __construct(private readonly BloodUnitCrossmatch $crossmatch) {}

    /**
     * The facility's patients matching what staff typed, as id => label, each that cannot be chosen followed by why. Nothing is
     * offered for a blank search, so the whole list is never read out.
     *
     * @return array<string, string>
     */
    public function search(BsfStaffAccount $staff, BloodUnit $unit, string $term): array
    {
        $words = array_values(array_filter(explode(' ', (string) PersonName::normalize($term))));

        if ($words === []) {
            return [];
        }

        $query = Patient::query()->forFacility($staff->bsf_verified_id);

        foreach ($words as $word) {
            $query->where('name', 'like', '%'.addcslashes($word, '\\%_').'%');
        }

        return $query->orderBy('name')->orderBy('birthdate')->limit(self::SEARCH_LIMIT)->get()
            ->mapWithKeys(fn (Patient $patient): array => [(string) $patient->getKey() => $this->label($patient, $unit)])
            ->all();
    }

    /** The patient as the picker shows them, with the reason when the unit cannot be crossmatched with them. */
    public function label(Patient $patient, BloodUnit $unit): string
    {
        $reason = $this->blocker($patient, $unit);

        return $reason === null ? $patient->label() : $patient->label().' — '.$reason;
    }

    /** The label of a chosen patient of this facility, or null when it has no such patient. */
    public function labelOf(BsfStaffAccount $staff, BloodUnit $unit, int|string $choice): ?string
    {
        $patient = ctype_digit((string) $choice) ? Patient::query()->forFacility($staff->bsf_verified_id)->find((int) $choice) : null;

        return $patient === null ? null : $this->label($patient, $unit);
    }

    /** The patient of the request the unit is reserved for, when the unit can be crossmatched with them; null otherwise. */
    public function reservedFor(BsfStaffAccount $staff, BloodUnit $unit): ?Patient
    {
        $patientId = $unit->request_id === null ? null : $this->ownRequests($staff)->whereKey($unit->request_id)->value('patient_id');

        return $patientId === null ? null : $this->find($staff, $unit, (int) $patientId);
    }

    /** The patient, if the unit can be crossmatched with them at this facility; null otherwise. */
    public function find(BsfStaffAccount $staff, BloodUnit $unit, int|string $patientId): ?Patient
    {
        $patient = ctype_digit((string) $patientId) ? Patient::query()->forFacility($staff->bsf_verified_id)->find((int) $patientId) : null;

        return $patient !== null && $this->blocker($patient, $unit) === null ? $patient : null;
    }

    /**
     * The open request of the patient the result is recorded against: the one the unit is linked to, else the emergency, else the
     * oldest. Null when the unit fits none of them.
     */
    public function requestFor(Patient $patient, BloodUnit $unit): ?BloodRequest
    {
        $query = BloodRequest::query()
            ->where('from_verified_bsf_id', $patient->bsf_verified_id)
            ->whereNull('from_unverified_bsf_id')
            ->where('patient_id', $patient->getKey())
            ->whereIn('status', array_map(fn (BloodRequestStatus $status): string => $status->value, self::OPEN))
            ->where('blood_type', $unit->type)
            ->where('rh_factor', $unit->rh_factor)
            ->whereHas('units', fn ($slots) => $slots
                ->where('component', $unit->component)
                ->where('status', '!=', RequestUnitStatus::Cancelled->value));

        if ($unit->request_id !== null) {
            $query->orderByRaw('id = ? desc', [$unit->request_id]);
        }

        return $query->orderByDesc('is_emergency')->orderBy('requested_at')->orderBy('id')->first();
    }

    /**
     * Why the unit cannot be crossmatched with the patient, or null when it can.
     */
    public function blocker(Patient $patient, BloodUnit $unit): ?string
    {
        if ($patient->isBlocked()) {
            return 'This patient is blocked.';
        }

        $result = $this->crossmatch->resultFor($unit, (int) $patient->getKey());

        if ($result !== null) {
            return $result === BloodUnitAction::PassedCrossmatching
                ? 'Already crossmatched: compatible.'
                : 'Already crossmatched: incompatible.';
        }

        if ($this->requestFor($patient, $unit) !== null) {
            return null;
        }

        $open = BloodRequest::query()
            ->where('from_verified_bsf_id', $patient->bsf_verified_id)
            ->whereNull('from_unverified_bsf_id')
            ->where('patient_id', $patient->getKey())
            ->whereIn('status', array_map(fn (BloodRequestStatus $status): string => $status->value, self::OPEN));

        if (! (clone $open)->exists()) {
            return 'No open blood request.';
        }

        if (! (clone $open)->where('blood_type', $unit->type)->where('rh_factor', $unit->rh_factor)->exists()) {
            return 'No open request for this unit\'s blood type.';
        }

        return 'No open request has a slot for this unit\'s component.';
    }

    /**
     * Why nothing can be crossmatched for the patient at all, or null when something can: for the button on the patient's page.
     */
    public function patientBlocker(Patient $patient): ?string
    {
        if ($patient->isBlocked()) {
            return 'This patient is blocked.';
        }

        return $this->openRequests($patient)->exists() ? null : 'No open blood request.';
    }

    /** How many units the picker lists at first (a grid of three by three), and how many each "View more" adds. */
    public const FIRST_PAGE = 9;

    public const PAGE = 6;

    /**
     * One page of the unit picker of the wizard opened from the patient's page. With nothing typed: the facility's stored units that
     * fit one of the patient's open requests and can be chosen, the one linked to a request of theirs first and then the soonest to
     * expire. Typed: the stored units whose serial number, outside serial number or DIN begins with it, each that cannot be chosen
     * carrying why. The units already added are left out.
     *
     * @param  list<string>  $added
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function unitCards(BsfStaffAccount $staff, Patient $patient, string $term = '', int $offset = 0, array $added = []): array
    {
        $term = trim(mb_substr($term, 0, 100));
        $query = $this->heldStored($staff)->when($added !== [], fn (Builder $units): Builder => $units->whereNotIn('serial_number', $added));
        $requests = $this->openRequests($patient)->with('units')->get();

        if ($term !== '') {
            $like = addcslashes($term, '\\%_').'%';

            $query->where(fn (Builder $match): Builder => $match
                ->where('serial_number', 'like', $like)
                ->orWhere('external_serial_number', 'like', $like)
                ->orWhere('external_din', 'like', $like));
        } else {
            if ($requests->isEmpty()) {
                return ['cards' => [], 'total' => 0];
            }

            $query->where(function (Builder $any) use ($requests): void {
                foreach ($requests as $request) {
                    $components = $request->units->where('status', '!=', RequestUnitStatus::Cancelled)->pluck('component')->unique()->all();

                    if ($components !== []) {
                        $any->orWhere(fn (Builder $fit): Builder => $fit
                            ->where('type', $request->blood_type)
                            ->where('rh_factor', $request->rh_factor)
                            ->whereIn('component', $components));
                    }
                }
            });
        }

        if ($requests->isNotEmpty()) {
            $query->orderByRaw('request_id in ('.implode(',', array_fill(0, $requests->count(), '?')).') desc', $requests->pluck('id')->all());
        }

        $total = (clone $query)->count();
        $units = $query->orderBy('expiration')->orderBy('serial_number')->offset(max(0, $offset))->limit($offset <= 0 ? self::FIRST_PAGE : self::PAGE)->get();

        return [
            'cards' => $units->map(fn (BloodUnit $unit): array => $this->card($patient, $unit))->values()->all(),
            'total' => $total,
        ];
    }

    /** What the picker draws of a unit: its card, the unit's page, and why it cannot be chosen for this patient, if it cannot. */
    public function card(Patient $patient, BloodUnit $unit): array
    {
        return [
            ...UnitCard::of($unit),
            'url' => BloodUnitResource::getUrl('view', ['record' => $unit]),
            'blocked' => $this->blocker($patient, $unit),
        ];
    }

    /**
     * The unit the wizard starts on: the facility's stored unit linked to an open request of the patient, when it can be chosen. Null
     * when none is, so the field starts empty.
     */
    public function linkedUnit(BsfStaffAccount $staff, Patient $patient): ?BloodUnit
    {
        $requestIds = $this->openRequests($patient)->pluck('id')->all();

        if ($requestIds === []) {
            return null;
        }

        return $this->heldStored($staff)->whereIn('request_id', $requestIds)->orderBy('expiration')->get()
            ->first(fn (BloodUnit $unit): bool => $this->blocker($patient, $unit) === null);
    }

    /** Why a unit that is not a stored, unexpired unit of the facility cannot be crossmatched, in words for the staff member. */
    public function notStoredReason(BsfStaffAccount $staff, BloodUnit $unit): ?string
    {
        if ((int) $unit->kept_by_verified_bsf !== (int) $staff->bsf_verified_id) {
            return 'No unit with that number is held by this facility.';
        }

        if ($unit->status !== BloodUnitStatus::Stored) {
            return 'Only a stored unit can be crossmatched: this one is '.mb_strtolower($unit->status->getLabel()).'.';
        }

        return $unit->expiration->isPast() ? 'This unit is past its expiration.' : null;
    }

    /** The unit, if the facility holds it in storage and it can be crossmatched with the patient; null otherwise. */
    public function findUnit(BsfStaffAccount $staff, Patient $patient, string $serial): ?BloodUnit
    {
        $unit = $this->heldStored($staff)->whereKey($serial)->first();

        return $unit !== null && $this->blocker($patient, $unit) === null ? $unit : null;
    }

    /** @return Builder<BloodUnit> */
    private function heldStored(BsfStaffAccount $staff): Builder
    {
        return BloodUnit::query()
            ->visibleTo($staff->bsf_verified_id)
            ->where('status', BloodUnitStatus::Stored->value)
            ->where('expiration', '>', now());
    }

    /** @return Builder<BloodRequest> */
    private function openRequests(Patient $patient): Builder
    {
        return BloodRequest::query()
            ->where('from_verified_bsf_id', $patient->bsf_verified_id)
            ->whereNull('from_unverified_bsf_id')
            ->where('patient_id', $patient->getKey())
            ->whereIn('status', array_map(fn (BloodRequestStatus $status): string => $status->value, self::OPEN));
    }

    /** @return Builder<BloodRequest> */
    private function ownRequests(BsfStaffAccount $staff): Builder
    {
        return BloodRequest::query()
            ->where('from_verified_bsf_id', $staff->bsf_verified_id)
            ->whereNull('from_unverified_bsf_id')
            ->whereIn('status', array_map(fn (BloodRequestStatus $status): string => $status->value, self::OPEN));
    }
}
