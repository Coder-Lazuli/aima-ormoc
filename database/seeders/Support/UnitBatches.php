<?php

namespace Database\Seeders\Support;

use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use Illuminate\Support\Str;

/**
 * R4.2.10: a unit set aside for another facility is in a batch for it; the batch holds the destination. The app does that
 * through an action with a staff member behind it (Reserve units, the collection, the link to a request). Seeders and test
 * fixtures that need a unit already set aside write the same rows directly, here, so the shape is made in one place.
 */
class UnitBatches
{
    /**
     * Puts the unit in a batch for a facility (a `blood_service_facilities` id): a new one, or `$into` when given. A request
     * target takes the request's id. The sender is the facility that holds the unit.
     *
     * @param  string|null  $createdBy  the staff account the batch is recorded against; the unit's own last writer when null
     */
    public static function place(
        BloodUnit $unit,
        int $destinationBsfId,
        BloodBatchStatus $status = BloodBatchStatus::Open,
        ?string $createdBy = null,
        ?string $requestId = null,
        ?BloodBatch $into = null,
    ): BloodBatch {
        $createdBy ??= (string) ($unit->updated_by ?? $unit->added_by);

        $batch = $into ?? BloodBatch::query()->create([
            'id' => (string) Str::uuid(),
            'from_verified_bsf_id' => $unit->kept_by_verified_bsf,
            'target_kind' => ($requestId === null ? BloodBatchTarget::Facility : BloodBatchTarget::Request)->value,
            'destination_bsf_id' => $destinationBsfId,
            'request_id' => $requestId,
            'status' => $status->value,
            'created_by' => $createdBy,
            'updated_by' => $createdBy,
            'dispatched_at' => in_array($status, [BloodBatchStatus::InTransit, BloodBatchStatus::Closed], true) ? now() : null,
            'dispatched_by' => in_array($status, [BloodBatchStatus::InTransit, BloodBatchStatus::Closed], true) ? $createdBy : null,
            'closed_at' => in_array($status, [BloodBatchStatus::Closed, BloodBatchStatus::Cancelled], true) ? now() : null,
        ]);

        $unit->update(['batch_id' => $batch->getKey()]);

        return $batch;
    }
}
