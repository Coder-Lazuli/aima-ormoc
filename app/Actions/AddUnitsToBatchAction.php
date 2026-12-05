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
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\IncomingReservationNotifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 1a: put units into a batch for another facility's stock, in a new batch or one that is
 * still open. The submit of the Reserve units page.
 *
 * Every unit is checked again here with the same rules the scan used (BatchUnitRules), under a lock, since another staff
 * member may have taken it since. The units that pass go in; those that do not are returned with the reason, and only
 * when none passes is nothing created. Each unit that goes in is set aside for the facility (the batch's destination) and carries the batch's id and has a RESERVED entry naming the batch. The batch gets one
 * entry for the submit, and the destination one notice with the number of units.
 */
class AddUnitsToBatchAction
{
    public function __construct(
        private readonly BatchUnitRules $rules,
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly IncomingReservationNotifier $notifier,
        private readonly BloodUnitExpiry $expiry,
    ) {}

    /**
     * @param  list<string>  $serialNumbers  the scanned units, by the system's serial number
     * @param  BloodBatch|null  $into  an open batch of the sender for the same facility, or null for a new one
     * @return array{batch: BloodBatch, added: Collection<int, BloodUnit>, refused: array<string, string>}
     */
    public function handle(
        BsfStaffAccount $actor,
        int $destinationBsfId,
        array $serialNumbers,
        ?BloodBatch $into = null,
        ?string $notes = null,
        ?int $baseVersion = null,
    ): array {
        $actor->loadMissing('bsfVerified');
        $sender = $actor->bsfVerified;

        if ($sender === null || ! $actor->isActive()) {
            throw new AuthorizationException('Only active staff of an active verified facility can set units aside.');
        }

        $serialNumbers = array_values(array_unique(array_map('strval', $serialNumbers)));

        if ($serialNumbers === []) {
            throw ValidationException::withMessages(['units' => 'Scan at least one unit.']);
        }

        $notes = $notes === null ? null : trim($notes);

        if ($notes !== null && mb_strlen($notes) > 2000) {
            throw ValidationException::withMessages(['notes' => 'The note may not be longer than 2000 characters.']);
        }

        // R4.2.8: an expired unit is held for discard first, in its own transaction so that a refusal cannot undo it.
        foreach (BloodUnit::query()->whereIn('serial_number', $serialNumbers)->get() as $candidate) {
            $this->expiry->settle($candidate);
        }

        $result = DB::transaction(function () use ($actor, $sender, $destinationBsfId, $serialNumbers, $into, $notes, $baseVersion): array {
            $batch = $into === null ? null : $this->lockedOpenBatch($into, $sender, $destinationBsfId, $baseVersion);

            if ($this->rules->destinationRefusal($destinationBsfId, $actor) !== null) {
                throw ValidationException::withMessages(['destination_bsf_id' => $this->rules->destinationRefusal($destinationBsfId, $actor)]);
            }

            /** @var Collection<int, BloodUnit> $units */
            $units = BloodUnit::query()->whereIn('serial_number', $serialNumbers)->lockForUpdate()->get()->keyBy('serial_number');

            $accepted = collect();
            $refused = [];

            foreach ($serialNumbers as $serial) {
                $unit = $units->get($serial);

                // A number that is not a unit this facility holds is not found: another facility's is never revealed.
                if ($unit === null || ! $this->rules->mayActOn($unit, $actor)) {
                    $refused[$serial] = 'Not found among the units this facility holds.';

                    continue;
                }

                if (($reason = $this->rules->unitRefusal($unit, $batch)) !== null) {
                    $refused[$serial] = $reason;

                    continue;
                }

                $accepted->push($unit);
            }

            if ($accepted->isEmpty()) {
                return ['batch' => null, 'added' => $accepted, 'refused' => $refused];
            }

            $created = $batch === null;
            $batch ??= BloodBatch::query()->create([
                'id' => (string) Str::uuid(),
                'from_verified_bsf_id' => $sender->getKey(),
                'target_kind' => BloodBatchTarget::Facility->value,
                'destination_bsf_id' => $destinationBsfId,
                'status' => BloodBatchStatus::Open->value,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);

            $destinationName = $batch->destination()->value('full_name');

            foreach ($accepted as $unit) {
                $this->lifecycle->recordInBatch(
                    $unit,
                    BloodUnitAction::Reserved,
                    $actor,
                    $batch->getKey(),
                    ['batch_id' => $batch->getKey()],
                    sprintf('Added to batch %s for %s.', $batch->reference(), $destinationName),
                    $notes,
                );
            }

            $this->recordBatchEvent($batch, $created ? BloodBatchAction::Created : BloodBatchAction::UnitsAdded, $actor, $accepted->count(), $destinationName, $notes);

            if (! $created) {
                $batch->update(['updated_at' => now(), 'updated_by' => $actor->getKey(), 'version' => $batch->version + 1]);
            }

            return ['batch' => $batch, 'added' => $accepted, 'refused' => $refused];
        }, 3);

        if ($result['batch'] === null) {
            // Nothing could go in: say why for each, on the units field, and create nothing.
            throw ValidationException::withMessages(['units' => collect($result['refused'])
                ->map(fn (string $reason, string $serial): string => Str::limit($serial, 8, '').': '.$reason)
                ->values()
                ->all()]);
        }

        $this->tell($result['batch'], $result['added']);

        return $result;
    }

    /** The open batch of the sender for this facility, locked, and as the actor saw it when they say which version. */
    private function lockedOpenBatch(BloodBatch $into, BsfVerified $sender, int $destinationBsfId, ?int $baseVersion): BloodBatch
    {
        $batch = BloodBatch::query()->whereKey($into->getKey())->lockForUpdate()->firstOrFail();

        if ((int) $batch->from_verified_bsf_id !== (int) $sender->getKey()) {
            throw new AuthorizationException('Only the facility that made a batch can add to it.');
        }

        if ($baseVersion !== null && (int) $baseVersion !== (int) $batch->version) {
            throw ValidationException::withMessages([
                'version' => 'This batch was changed by someone else. Refresh and try again.',
            ]);
        }

        if ($batch->status !== BloodBatchStatus::Open) {
            throw ValidationException::withMessages(['batch' => 'A batch a courier has can no longer be added to.']);
        }

        if ($batch->target_kind !== BloodBatchTarget::Facility || (int) $batch->destination_bsf_id !== $destinationBsfId) {
            throw ValidationException::withMessages(['batch' => 'That batch is for another target.']);
        }

        return $batch;
    }

    private function recordBatchEvent(BloodBatch $batch, BloodBatchAction $action, BsfStaffAccount $actor, int $count, ?string $destinationName, ?string $notes): void
    {
        $batch->timeline()->create([
            'action' => $action,
            'recorded_by' => $actor->getKey(),
            'description' => $action === BloodBatchAction::Created
                ? sprintf('Batch created for %s with %d %s.', $destinationName, $count, Str::plural('unit', $count))
                : sprintf('%d %s added.', $count, Str::plural('unit', $count)),
            'notes' => $notes,
            'details' => ['units' => $count],
            'occured_at' => now(),
        ]);
    }

    /** One notice to the receiving facility for the whole submit, when it is verified (an unverified one has nobody here). */
    private function tell(BloodBatch $batch, Collection $units): void
    {
        $verified = BsfVerified::query()->where('bsf_id', $batch->destination_bsf_id)->first();

        if ($verified !== null) {
            $this->notifier->notifyStored($units, $verified, ['blood_batch_id' => $batch->getKey()]);
        }
    }
}
