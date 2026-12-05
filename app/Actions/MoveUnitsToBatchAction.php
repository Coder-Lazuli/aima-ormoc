<?php

namespace App\Actions;

use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodUnitAction;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BatchMembership;
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\IncomingReservationNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 1a: move units from one open batch to another, in one step: one MOVED entry on each unit,
 * whatever the new target. With the same facility nobody is told anything; to another facility the old one is told the
 * units are withdrawn, and the new one that units are coming. Moving to no batch makes a new one, for the same facility or for
 * the one given. A batch left empty is cancelled. A move that involves a request's batch is MoveBatchUnitsAction's.
 */
class MoveUnitsToBatchAction
{
    public function __construct(
        private readonly BatchMembership $batches,
        private readonly BatchUnitRules $rules,
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly IncomingReservationNotifier $notifier,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    /**
     * @param  list<string>  $serialNumbers  units of the batch, by serial number
     * @param  BloodBatch|null  $to  another open batch of the sender, or null for a new one
     * @param  int|null  $newDestinationBsfId  for a new batch, the facility it is for (the same facility as this batch when null)
     * @return array{from: BloodBatch, to: BloodBatch, moved: Collection<int, BloodUnit>}
     */
    public function handle(BloodBatch $from, array $serialNumbers, ?BloodBatch $to, BsfStaffAccount $actor, ?int $baseVersion = null, ?int $newDestinationBsfId = null): array
    {
        $serialNumbers = array_values(array_unique(array_map('strval', $serialNumbers)));

        if ($serialNumbers === []) {
            throw ValidationException::withMessages(['units' => 'Choose the units to move.']);
        }

        if ($to !== null && (string) $to->getKey() === (string) $from->getKey()) {
            throw ValidationException::withMessages(['batch' => 'Choose another batch to move them to.']);
        }

        // R4.2.8: an expired unit is held for discard first, in its own transaction so that a refusal cannot undo it; it then cannot
        // be moved into a batch for another facility.
        foreach (BloodUnit::query()->whereIn('serial_number', $serialNumbers)->get() as $candidate) {
            $this->expiry->settle($candidate);
        }

        $result = DB::transaction(function () use ($from, $serialNumbers, $to, $actor, $baseVersion, $newDestinationBsfId): array {
            // Locked in one order, so two moves the other way round cannot wait on each other.
            [$firstId, $secondId] = collect([(string) $from->getKey(), (string) ($to?->getKey() ?? $from->getKey())])->sort()->values()->all();
            $locked = collect([$firstId, $secondId])->unique()->mapWithKeys(fn (string $id): array => [$id => BloodBatch::query()->whereKey($id)->lockForUpdate()->firstOrFail()]);

            $from = $this->batches->lockedOwn($locked[(string) $from->getKey()], $actor, [BloodBatchStatus::Open], $baseVersion);

            // R4.2.10: a unit of a request batch holds a slot of that request; to send it elsewhere it is released and linked again.
            if ($from->target_kind !== BloodBatchTarget::Facility) {
                throw ValidationException::withMessages(['batch' => 'Units of a request batch are released and linked again, not moved.']);
            }

            if ($to !== null) {
                $to = $this->batches->lockedOwn($locked[(string) $to->getKey()], $actor, [BloodBatchStatus::Open]);

                if ($to->target_kind !== BloodBatchTarget::Facility) {
                    throw ValidationException::withMessages(['batch' => 'That batch is not for a facility\'s stock.']);
                }
            }

            $destinationId = (int) ($to?->destination_bsf_id ?? $newDestinationBsfId ?? $from->destination_bsf_id);

            if (($reason = $this->rules->destinationRefusal($destinationId, $actor)) !== null) {
                throw ValidationException::withMessages(['batch' => $reason]);
            }

            $units = $from->units()->whereIn('serial_number', $serialNumbers)->lockForUpdate()->get();

            if ($units->count() !== count($serialNumbers)) {
                throw ValidationException::withMessages(['units' => 'Only units that are in this batch can be moved from it.']);
            }

            $created = $to === null;
            $to ??= BloodBatch::query()->create([
                'id' => (string) Str::uuid(),
                'from_verified_bsf_id' => $from->from_verified_bsf_id,
                'target_kind' => BloodBatchTarget::Facility->value,
                'destination_bsf_id' => $destinationId,
                'status' => BloodBatchStatus::Open->value,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);

            $destinationName = $to->destination()->value('full_name');

            foreach ($units as $unit) {
                $this->lifecycle->recordInBatch(
                    $unit,
                    BloodUnitAction::Moved,
                    $actor,
                    $to->getKey(),
                    ['batch_id' => $to->getKey()],
                    sprintf('Moved from batch %s to batch %s for %s.', $from->reference(), $to->reference(), $destinationName),
                );
            }

            $count = $units->count();
            $noun = $count === 1 ? 'unit' : 'units';

            $from->timeline()->create([
                'action' => BloodBatchAction::UnitsRemoved,
                'recorded_by' => $actor->getKey(),
                'description' => sprintf('%d %s moved to batch %s.', $count, $noun, $to->reference()),
                'details' => ['units' => $count, 'moved_to' => $to->getKey()],
                'occured_at' => now(),
            ]);
            $from->update(['updated_at' => now(), 'updated_by' => $actor->getKey(), 'version' => $from->version + 1]);

            $to->timeline()->create([
                'action' => $created ? BloodBatchAction::Created : BloodBatchAction::UnitsAdded,
                'recorded_by' => $actor->getKey(),
                'description' => $created
                    ? sprintf('Batch created for %s with %d %s moved from batch %s.', $destinationName, $count, $noun, $from->reference())
                    : sprintf('%d %s moved in from batch %s.', $count, $noun, $from->reference()),
                'details' => ['units' => $count, 'moved_from' => $from->getKey()],
                'occured_at' => now(),
            ]);

            if (! $created) {
                $to->update(['updated_at' => now(), 'updated_by' => $actor->getKey(), 'version' => $to->version + 1]);
            }

            if (! $from->units()->exists()) {
                $this->batches->endEmpty($from->refresh(), $actor);
            }

            $this->tell($from, $to, $units, $actor);

            return ['from' => $from->refresh(), 'to' => $to->refresh(), 'moved' => $units];
        }, 3);

        return $result;
    }

    /** To another facility: the old one hears the units are withdrawn, the new one that units are coming. */
    private function tell(BloodBatch $from, BloodBatch $to, Collection $units, BsfStaffAccount $actor): void
    {
        if ((int) $from->destination_bsf_id === (int) $to->destination_bsf_id) {
            return;
        }

        $old = BsfVerified::query()->where('bsf_id', $from->destination_bsf_id)->first();
        $new = BsfVerified::query()->where('bsf_id', $to->destination_bsf_id)->first();

        if ($old !== null) {
            $this->notifier->notifyBatchWithdrawn($units, $from->sender, $old, 'The sending facility moved them to another destination.', $actor, $from);
        }

        if ($new !== null) {
            $this->notifier->notifyStored($units, $new, ['blood_batch_id' => $to->getKey()]);
        }
    }
}
