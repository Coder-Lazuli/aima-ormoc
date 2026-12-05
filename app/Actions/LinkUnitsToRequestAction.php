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
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BatchRequestRules;
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\BloodUnits\IncomingReservationNotifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 2: link scanned units to a blood request, each to the first open slot of its component.
 * The submit of the request page's Link units.
 *
 * For this facility's own request the units are already where they are needed, so they go straight onto the slots, on site,
 * with no batch. For another facility's published request the units join a batch whose target is that request (a new one, or
 * an open batch for it), set aside for the requesting facility, which is told once for the whole submit; the batch is then
 * handed over like any other and its slots move to in transit and on site with it.
 *
 * Every unit is checked again here with the rules the scan used. The units that pass go in; the others are returned with the
 * reason, and only when none passes is nothing created.
 */
class LinkUnitsToRequestAction
{
    public function __construct(
        private readonly BatchRequestRules $rules,
        private readonly BatchUnitRules $unitRules,
        private readonly BatchMembership $batches,
        private readonly EarmarkRequestUnitAction $earmark,
        private readonly IncomingReservationNotifier $notifier,
    ) {}

    /**
     * @param  list<string>  $serialNumbers  the scanned units, by serial number
     * @param  BloodBatch|null  $into  an open batch of the sender for this request (another facility's request only)
     * @return array{batch: ?BloodBatch, linked: Collection<int, BloodUnit>, refused: array<string, string>}
     */
    public function handle(BsfStaffAccount $actor, BloodRequest $request, array $serialNumbers, ?BloodBatch $into = null, ?string $notes = null, ?int $baseVersion = null): array
    {
        $actor->loadMissing('bsfVerified');
        $facility = $actor->bsfVerified;

        if ($facility === null || ! $actor->isActive()) {
            throw new AuthorizationException('Only active staff of an active verified facility can link units to a request.');
        }

        if (($reason = $this->rules->requestRefusal($request, $actor)) !== null) {
            throw ValidationException::withMessages(['request' => $reason]);
        }

        $serialNumbers = array_values(array_unique(array_map('strval', $serialNumbers)));

        if ($serialNumbers === []) {
            throw ValidationException::withMessages(['units' => 'Scan at least one unit.']);
        }

        $notes = $notes === null ? null : trim($notes);

        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'The note may not be longer than 2000 characters.']);
        }

        $own = (int) $request->from_verified_bsf_id === (int) $facility->getKey();

        $result = DB::transaction(function () use ($actor, $facility, $request, $serialNumbers, $into, $notes, $own, $baseVersion): array {
            $batch = null;
            $created = false;

            if (! $own) {
                if ($into !== null) {
                    $batch = $this->batches->lockedOwn($into, $actor, [BloodBatchStatus::Open], $baseVersion);

                    if ($batch->target_kind !== BloodBatchTarget::Request || (string) $batch->request_id !== (string) $request->getKey()) {
                        throw ValidationException::withMessages(['batch' => 'That batch is for another request.']);
                    }
                } else {
                    $created = true;
                    $batch = BloodBatch::query()->create([
                        'id' => (string) Str::uuid(),
                        'from_verified_bsf_id' => $facility->getKey(),
                        'target_kind' => BloodBatchTarget::Request->value,
                        'destination_bsf_id' => $request->fromBsfVerified->bsf_id,
                        'request_id' => $request->getKey(),
                        'status' => BloodBatchStatus::Open->value,
                        'created_by' => $actor->getKey(),
                        'updated_by' => $actor->getKey(),
                    ]);
                }
            }

            $units = BloodUnit::query()->whereIn('serial_number', $serialNumbers)->lockForUpdate()->get()->keyBy('serial_number');
            $linked = collect();
            $refused = [];
            $usedSlots = [];

            foreach ($serialNumbers as $serial) {
                $unit = $units->get($serial);

                // A number that is not a unit this facility holds is not found: another facility's is never revealed.
                if ($unit === null || ! $this->unitRules->mayActOn($unit, $actor)) {
                    $refused[$serial] = 'Not found among the units this facility holds.';

                    continue;
                }

                if (($reason = $this->rules->unitRefusal($unit, $request, [], $batch)) !== null) {
                    $refused[$serial] = $reason;

                    continue;
                }

                $slot = $request->units()
                    ->where('status', RequestUnitStatus::Pending->value)
                    ->where('component', $unit->component)
                    ->whereNotIn('id', $usedSlots)
                    ->orderBy('id')
                    ->first();

                if ($slot === null) {
                    $refused[$serial] = 'The request has no open slot for this component.';

                    continue;
                }

                try {
                    $this->earmark->handle($slot, (string) $unit->getKey(), $facility, $actor, notes: $notes, batchId: $batch?->getKey());
                } catch (ValidationException $exception) {
                    $refused[$serial] = (string) collect($exception->errors())->flatten()->first();

                    continue;
                }

                $usedSlots[] = $slot->getKey();
                $linked->push($unit->refresh());
            }

            if ($linked->isEmpty()) {
                throw ValidationException::withMessages(['units' => collect($refused)
                    ->map(fn (string $reason, string $serial): string => Str::limit($serial, 8, '').': '.$reason)
                    ->values()
                    ->all()]);
            }

            if ($batch !== null) {
                $count = $linked->count();
                $noun = $count === 1 ? 'unit' : 'units';

                $batch->timeline()->create([
                    'action' => $created ? BloodBatchAction::Created : BloodBatchAction::UnitsAdded,
                    'recorded_by' => $actor->getKey(),
                    'description' => $created
                        ? sprintf('Batch created for request %s with %d %s.', $request->reference(), $count, $noun)
                        : sprintf('%d %s added for request %s.', $count, $noun, $request->reference()),
                    'notes' => $notes,
                    'details' => ['units' => $count],
                    'occured_at' => now(),
                ]);

                if (! $created) {
                    $batch->update(['updated_at' => now(), 'updated_by' => $actor->getKey(), 'version' => $batch->version + 1]);
                }
            }

            return ['batch' => $batch, 'linked' => $linked, 'refused' => $refused];
        }, 3);

        // One notice to the requesting facility for the whole submit.
        if ($result['batch'] !== null && $request->fromBsfVerified !== null) {
            $this->notifier->notifyStored($result['linked'], $request->fromBsfVerified, ['blood_batch_id' => $result['batch']->getKey(), 'request_id' => $request->getKey()]);
        }

        return $result;
    }
}
