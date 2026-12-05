<?php

namespace App\Actions;

use App\Enums\BloodBatchStatus;
use App\Models\BloodBatch;
use App\Models\BsfStaffAccount;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149): the sender cancels a batch a courier does not have yet, with a reason: every unit is released
 * (ReleaseUnitsFromBatchAction: the reservation ends, a request's slot reopens, and the batch, left empty, is cancelled), and the
 * facility it was for is told once. Once a courier has the batch the way back is ReturnBatchAction ("Not delivered"), and one that
 * has ended cannot be cancelled.
 */
class CancelBatchAction
{
    public function __construct(
        private readonly ReleaseUnitsFromBatchAction $releases,
    ) {}

    public function handle(BloodBatch $batch, BsfStaffAccount $actor, string $reason, ?int $baseVersion = null): BloodBatch
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages([
                'reason' => $reason === '' ? 'Say why the batch is cancelled.' : 'The reason may not be longer than 2000 characters.',
            ]);
        }

        if ($batch->status !== BloodBatchStatus::Open) {
            throw ValidationException::withMessages(['batch' => $batch->status === BloodBatchStatus::InTransit
                ? 'A courier has this batch: if it was not delivered, return it to stock.'
                : 'A batch that has ended cannot be cancelled.']);
        }

        $serials = $batch->units()->pluck('serial_number')->map(fn ($serial): string => (string) $serial)->all();

        if ($serials === []) {
            throw ValidationException::withMessages(['batch' => 'This batch has no unit left to return.']);
        }

        $this->releases->handle($batch, $serials, $actor, $reason, $baseVersion);

        return $batch->refresh();
    }
}
