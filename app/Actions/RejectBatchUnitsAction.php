<?php

namespace App\Actions;

use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\IncomingReservationNotifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149), slice 1b: an administrator of the receiving facility turns down units of a batch before a courier
 * has it, with a reason (R4.2.7). The units go back to the sender as free stock, one by one through the single-unit
 * rejection; the sender is told once for the whole action, and a batch left with no unit is cancelled. All or nothing: if
 * any unit cannot be turned down, none is.
 */
class RejectBatchUnitsAction
{
    public function __construct(
        private readonly RejectIncomingUnitAction $rejections,
        private readonly IncomingReservationNotifier $notifier,
    ) {}

    /** Why units cannot be turned down in this batch now, or null when they can (the page's disabled button and the refusal). */
    public static function whyNot(BloodBatch $batch): ?string
    {
        return $batch->status === BloodBatchStatus::Open
            ? null
            : 'A courier has this batch, so its units can no longer be turned down. Confirm receipt when it arrives.';
    }

    /**
     * @param  list<string>|null  $serialNumbers  the units to turn down; null for every unit still in the batch
     * @return Collection<int, BloodUnit>
     */
    public function handle(BloodBatch $batch, ?array $serialNumbers, string $reason, BsfStaffAccount $actor): Collection
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages([
                'reason' => $reason === '' ? 'Say why these units are not wanted.' : 'The reason may not be longer than 2000 characters.',
            ]);
        }

        $actor->loadMissing('bsfVerified');

        if (
            $actor->bsfVerified === null
            || ! $actor->isActive()
            || $actor->role !== 'ADMINISTRATOR'
            || (int) $actor->bsfVerified->bsf_id !== (int) $batch->destination_bsf_id
        ) {
            throw new AuthorizationException('Only an administrator of the facility this batch is for can turn its units down.');
        }

        return DB::transaction(function () use ($batch, $serialNumbers, $reason, $actor): Collection {
            $locked = BloodBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();

            if (($why = self::whyNot($locked)) !== null) {
                throw ValidationException::withMessages(['batch' => $why]);
            }

            $units = $locked->units()
                ->when($serialNumbers !== null, fn ($query) => $query->whereIn('serial_number', array_values(array_unique(array_map('strval', $serialNumbers)))))
                ->lockForUpdate()
                ->get();

            if ($units->isEmpty() || ($serialNumbers !== null && $units->count() !== count(array_unique($serialNumbers)))) {
                throw ValidationException::withMessages(['units' => 'Choose units that are in this batch.']);
            }

            // Written before the units leave, so an emptied batch's own entry (cancelled) comes after it. The sender's log
            // names no one of the receiving facility.
            $locked->timeline()->create([
                'action' => BloodBatchAction::UnitsRemoved,
                'recorded_by' => null,
                'description' => sprintf('%d %s declined by the receiving facility.', $units->count(), $units->count() === 1 ? 'unit' : 'units'),
                'notes' => $reason,
                'details' => ['units' => $units->count(), 'declined' => true],
                'occured_at' => now(),
            ]);

            foreach ($units as $unit) {
                $this->rejections->handle($unit, $reason, $actor, notify: false);
            }

            $this->notifier->notifyBatchRejected($units, $locked->sender, $actor->bsfVerified, $reason, $locked);

            return $units;
        }, 3);
    }
}
