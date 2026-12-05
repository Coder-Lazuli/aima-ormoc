<?php

namespace App\Actions;

use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\RequestUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodUnits\BatchPaperRequestRules;
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\Donations\BloodRequestSlotMatcher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 3: stored units go to an unverified facility's paper request, as a batch made in one submit.
 * It replaces the unit page's Reserve wizard, which made the request for one unit.
 *
 * The request and its batch are made together and the batch is never added to afterwards: a paper request is one patient's
 * need, so it is whole or it does not exist. Every scanned unit is checked again here under a lock with the rules the scan
 * used, and when any unit fails, nothing is created and every failure is named. The request is for the blood type the facility
 * names, with one slot per unit (of whatever component the unit is), each linked at once to its unit, which reads ready
 * for pickup. Nobody is told: the facility has nobody here. The sender hands the batch to the courier like any
 * other; the units then leave the system and the batch closes at the handoff (DispatchBatchAction).
 */
class ReservePaperRequestBatchAction
{
    public function __construct(
        private readonly BatchPaperRequestRules $rules,
        private readonly BatchUnitRules $unitRules,
        private readonly CreateBloodRequestAction $createRequest,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly BloodRequestVisibility $visibility,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    /**
     * @param  int  $facilityBsfId  the unverified facility, by its `blood_service_facilities` id
     * @param  array<string, mixed>  $patient  physician, patient_name, and paper_blood_group, the blood type the paper asks for ("O+")
     * @param  list<string>  $serialNumbers  the scanned units, by serial number
     * @return array{batch: BloodBatch, request: BloodRequest, units: Collection<int, BloodUnit>}
     */
    public function handle(BsfStaffAccount $actor, int $facilityBsfId, array $patient, array $serialNumbers, ?string $notes = null): array
    {
        $actor->loadMissing('bsfVerified');
        $sender = $actor->bsfVerified;

        if ($sender === null || ! $actor->isActive() || ! $this->visibility->actsOnRequests($actor)) {
            throw new AuthorizationException('Only active staff of an active verified facility can reserve units for a paper request.');
        }

        $serialNumbers = array_values(array_unique(array_map('strval', $serialNumbers)));

        if ($serialNumbers === []) {
            throw ValidationException::withMessages(['units' => 'Scan at least one unit.']);
        }

        $notes = $notes === null || trim($notes) === '' ? null : trim($notes);

        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'The note may not be longer than 2000 characters.']);
        }

        if (($reason = $this->rules->facilityRefusal($facilityBsfId)) !== null) {
            throw ValidationException::withMessages(['paper_facility_id' => $reason]);
        }

        $group = (string) ($patient['paper_blood_group'] ?? '');
        $bloodType = BatchPaperRequestRules::split($group);

        if ($bloodType === null) {
            throw ValidationException::withMessages(['paper_blood_group' => 'Choose the blood type the request asks for.']);
        }

        // R4.2.8: an expired unit is held for discard first, in its own transaction so that a refusal cannot undo it.
        foreach (BloodUnit::query()->whereIn('serial_number', $serialNumbers)->get() as $candidate) {
            $this->expiry->settle($candidate);
        }

        return DB::transaction(function () use ($actor, $sender, $facilityBsfId, $patient, $serialNumbers, $notes, $group, $bloodType): array {
            $found = BloodUnit::query()->whereIn('serial_number', $serialNumbers)->lockForUpdate()->get()->keyBy('serial_number');

            $refused = [];
            $units = collect();

            foreach ($serialNumbers as $serial) {
                $unit = $found->get($serial);

                // A number that is not a unit this facility holds is not found: another facility's is never revealed.
                if ($unit === null || ! $this->unitRules->mayActOn($unit, $actor)) {
                    $refused[$serial] = 'Not found among the units this facility holds.';

                    continue;
                }

                $units->push($unit);
            }

            $refused += $this->rules->refusals($units, $group);

            if ($refused !== []) {
                throw ValidationException::withMessages(['units' => collect($refused)
                    ->map(fn (string $reason, string $serial): string => Str::limit($serial, 8, '').': '.$reason)
                    ->values()
                    ->all()]);
            }

            $unverifiedId = BsfUnverified::query()->where('bsf_id', $facilityBsfId)->notPromoted()->value('id');

            $request = $this->createRequest->handle(
                [
                    'physician' => $patient['physician'] ?? null,
                    'patient_name' => $patient['patient_name'] ?? null,
                    'blood_type' => $bloodType[0],
                    'rh_factor' => $bloodType[1],
                    'slots' => $units->map(fn (BloodUnit $unit): array => ['component' => (string) $unit->component, 'quantity' => 1])->all(),
                ],
                $actor,
                (int) $unverifiedId,
                mirrorsPaper: false,
            );

            $batch = BloodBatch::query()->create([
                'id' => (string) Str::uuid(),
                'from_verified_bsf_id' => $sender->getKey(),
                'target_kind' => BloodBatchTarget::Request->value,
                'destination_bsf_id' => $facilityBsfId,
                'request_id' => $request->getKey(),
                'status' => BloodBatchStatus::Open->value,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);

            foreach ($units as $unit) {
                // One slot per unit, each waiting until its unit is linked: the first slot still waiting for the unit's component.
                $slot = $request->units()
                    ->where('component', (string) $unit->component)
                    ->where('status', RequestUnitStatus::Pending->value)
                    ->firstOrFail();

                $this->matcher->earmarkStoredUnit($slot, $unit, $sender, $actor, $notes, $batch->getKey());
            }

            $this->requests->recompute($request, $actor);

            $count = $units->count();

            $batch->timeline()->create([
                'action' => BloodBatchAction::Created,
                'recorded_by' => $actor->getKey(),
                'description' => sprintf(
                    'Batch created for paper request %s with %d %s.',
                    $request->reference(),
                    $count,
                    $count === 1 ? 'unit' : 'units',
                ),
                'notes' => $notes,
                'details' => ['units' => $count],
                'occured_at' => now(),
            ]);

            return ['batch' => $batch->refresh(), 'request' => $request->refresh(), 'units' => $units->map->refresh()];
        }, 3);
    }
}
