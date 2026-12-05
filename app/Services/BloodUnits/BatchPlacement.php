<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * R4.2.10 (drafted, B149), slice 4: the batch a unit joins when the system, not a staff member scanning, sets it aside: at
 * collection for a donation made for another facility's stock or request, and at processing for what the bag yields.
 *
 * The sender's newest open batch for the same target is used, so the units of a donation (or of several) go together; when
 * there is none, a new one is made. A paper request's batch is made with its request, so the one open batch for that request
 * is the donation's own. A batch a courier has is never joined. The batch gets an entry only when it is made: each unit's own
 * entry (RESERVED, naming the batch) already says that it joined.
 */
class BatchPlacement
{
    /** The sender's batch for another facility's stock: its newest open one for that facility, or a new one. */
    public function forFacility(BsfVerified $sender, BsfStaffAccount $actor, int $destinationBsfId, string $because, ?CarbonInterface $at = null): BloodBatch
    {
        return $this->openOrNew($sender, $actor, BloodBatchTarget::Facility, $destinationBsfId, null, $because, $at);
    }

    /**
     * The sender's batch for a request of another facility (verified, or an unverified facility's paper request): its newest
     * open one for that request, or a new one. Null for the sender's own request, whose units need no batch.
     */
    public function forRequest(BsfVerified $sender, BsfStaffAccount $actor, BloodRequest $request, string $because, ?CarbonInterface $at = null): ?BloodBatch
    {
        $destinationBsfId = $request->from_unverified_bsf_id !== null
            ? $request->fromBsfUnverified?->bsf_id
            : ($request->fromBsfVerified !== null && (int) $request->fromBsfVerified->getKey() !== (int) $sender->getKey()
                ? $request->fromBsfVerified->bsf_id
                : null);

        if ($destinationBsfId === null) {
            return null;
        }

        return $this->openOrNew($sender, $actor, BloodBatchTarget::Request, (int) $destinationBsfId, (string) $request->getKey(), $because, $at);
    }

    private function openOrNew(BsfVerified $sender, BsfStaffAccount $actor, BloodBatchTarget $kind, int $destinationBsfId, ?string $requestId, string $because, ?CarbonInterface $at): BloodBatch
    {
        $open = BloodBatch::query()
            ->open()
            ->from($sender->getKey())
            ->to($destinationBsfId)
            ->where('target_kind', $kind->value)
            ->when($requestId === null, fn ($query) => $query->whereNull('request_id'), fn ($query) => $query->where('request_id', $requestId))
            ->latest('created_at')
            ->lockForUpdate()
            ->first();

        if ($open !== null) {
            $open->update(['updated_at' => now(), 'updated_by' => $actor->getKey(), 'version' => $open->version + 1]);

            return $open;
        }

        $batch = BloodBatch::query()->create([
            'id' => (string) Str::uuid(),
            'from_verified_bsf_id' => $sender->getKey(),
            'target_kind' => $kind->value,
            'destination_bsf_id' => $destinationBsfId,
            'request_id' => $requestId,
            'status' => BloodBatchStatus::Open->value,
            'created_by' => $actor->getKey(),
            'updated_by' => $actor->getKey(),
        ]);

        $batch->timeline()->create([
            'action' => BloodBatchAction::Created,
            'recorded_by' => $actor->getKey(),
            'description' => 'Batch created '.$because.'.',
            'occured_at' => $at ?? now(),
        ]);

        return $batch;
    }
}
