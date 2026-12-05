<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Models\BloodBatch;
use App\Models\BsfStaffAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10: what the actions that change a batch share: taking the sender's batch under a lock, and ending a batch that has
 * no unit left, whichever way its last unit went (released, moved, received, rejected, returned).
 */
class BatchMembership
{
    /**
     * The batch, locked, when the actor is of the facility that made it and it is in one of the statuses the change needs;
     * as the actor saw it when they say which version that was.
     *
     * @param  list<BloodBatchStatus>  $statuses
     */
    public function lockedOwn(BloodBatch|string $batch, BsfStaffAccount $actor, array $statuses, ?int $baseVersion = null): BloodBatch
    {
        $locked = BloodBatch::query()->whereKey($batch instanceof BloodBatch ? $batch->getKey() : $batch)->lockForUpdate()->firstOrFail();

        $actor->loadMissing('bsfVerified');

        if (! $actor->isActive() || (int) $locked->from_verified_bsf_id !== (int) $actor->bsf_verified_id) {
            throw new AuthorizationException('Only active staff of the facility that made a batch can change it.');
        }

        if ($baseVersion !== null && (int) $baseVersion !== (int) $locked->version) {
            throw ValidationException::withMessages([
                'version' => 'This batch was changed by someone else. Refresh and try again.',
            ]);
        }

        if (($refusal = $this->statusRefusal($locked->status, $statuses)) !== null) {
            throw ValidationException::withMessages(['batch' => $refusal]);
        }

        return $locked;
    }

    /**
     * Why a batch in this status cannot take the change, in words for the staff member, or null when it can. The one answer
     * the server's refusal and the page's disabled button share.
     *
     * @param  list<BloodBatchStatus>  $allowed
     */
    public function statusRefusal(BloodBatchStatus $status, array $allowed): ?string
    {
        if (in_array($status, $allowed, true)) {
            return null;
        }

        return match ($status) {
            BloodBatchStatus::Open => 'A courier does not have this batch yet.',
            BloodBatchStatus::InTransit => 'A courier has this batch, so it can no longer be changed.',
            default => 'This batch is '.strtolower($status->getLabel()).'.',
        };
    }

    /**
     * A unit has left the batch some other way than through the batch's own actions (the receiver took it or declined it,
     * it expired): the batch ends when none is left. An open batch that empties is cancelled, one a courier had is closed.
     */
    public function unitLeft(?string $batchId, ?BsfStaffAccount $actor): void
    {
        // A unit that was in no batch has nothing to end.
        if ($batchId === null) {
            return;
        }

        $batch = BloodBatch::query()->whereKey($batchId)->lockForUpdate()->first();

        if ($batch !== null && $batch->status->isActive() && ! $batch->units()->exists()) {
            $this->endEmpty($batch, $actor);
        }
    }

    /** Ends a batch with no unit in it: cancelled if it never left, closed if it did. */
    public function endEmpty(BloodBatch $batch, ?BsfStaffAccount $actor): void
    {
        $cancelled = $batch->status === BloodBatchStatus::Open;

        $batch->update([
            'status' => $cancelled ? BloodBatchStatus::Cancelled->value : BloodBatchStatus::Closed->value,
            'closed_at' => now(),
            'updated_at' => now(),
            'version' => $batch->version + 1,
            ...($actor === null ? [] : ['updated_by' => $actor->getKey()]),
        ]);

        $batch->timeline()->create([
            'action' => $cancelled ? BloodBatchAction::Cancelled : BloodBatchAction::Closed,
            'recorded_by' => $actor?->getKey(),
            'description' => $cancelled ? 'Batch cancelled: no unit is left in it.' : 'Batch closed: every unit has been received, returned or turned down.',
            'occured_at' => now(),
        ]);
    }
}
