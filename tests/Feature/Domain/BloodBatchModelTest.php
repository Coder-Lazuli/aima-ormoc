<?php

use App\Enums\BloodBatchStage;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodUnitStatus;
use App\Models\BloodBatch;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, B149 — the batch's tables and models (slice 1a): one sender and one target, a unit that holds its batch's id, the
| batch's own timeline, and the stage an open batch reads as, worked out from its units and never stored.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'ADMINISTRATOR');
});

function batchTo(object $test, array $overrides = []): BloodBatch
{
    return BloodBatch::query()->create([
        'id' => (string) Str::uuid(),
        'from_verified_bsf_id' => $test->bank->getKey(),
        'target_kind' => BloodBatchTarget::Facility->value,
        'destination_bsf_id' => $test->peer->bsf_id,
        'status' => BloodBatchStatus::Open->value,
        'created_by' => $test->staff->getKey(),
        'updated_by' => $test->staff->getKey(),
        ...$overrides,
    ]);
}

it('holds a request target only with a request, and a facility target only without one', function (): void {
    $request = T::request($this->bank, $this->staff);

    $byRequest = batchTo($this, ['target_kind' => BloodBatchTarget::Request->value, 'request_id' => $request->getKey()]);

    expect($byRequest->request->is($request))->toBeTrue()
        ->and(fn () => batchTo($this, ['target_kind' => BloodBatchTarget::Request->value]))->toThrow(QueryException::class)
        ->and(fn () => batchTo($this, ['request_id' => $request->getKey()]))->toThrow(QueryException::class);
});

it('reads as waiting for screening while any unit is not stored yet, and ready for pickup when all are (R4.2.10)', function (): void {
    $batch = batchTo($this);

    // An empty batch has nothing waiting.
    expect($batch->stage())->toBe(BloodBatchStage::ReadyForPickup);

    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['batch_id' => $batch->getKey()]);
    $screening = T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined, ['batch_id' => $batch->getKey()]);

    expect($batch->fresh()->stage())->toBe(BloodBatchStage::WaitingForScreening)
        ->and($batch->fresh()->waitingUnitCount())->toBe(1)
        ->and($batch->fresh()->stateLabel())->toBe('Waiting for screening')
        // The list's own count gives the same answer without reading the units batch by batch.
        ->and(BloodBatch::query()->withWaitingCount()->find($batch->getKey())->stage())->toBe(BloodBatchStage::WaitingForScreening);

    $screening->update(['status' => BloodUnitStatus::Stored->value]);

    expect($batch->fresh()->stage())->toBe(BloodBatchStage::ReadyForPickup)
        ->and($batch->fresh()->stateLabel())->toBe('Ready for pickup')
        // The sender reads it as just ready: the courier is the one who picks it up.
        ->and($batch->fresh()->stateLabel(forSender: true))->toBe('Ready');

    // Once it is no longer open the status says where it is, not a stage.
    $batch->update(['status' => BloodBatchStatus::InTransit->value]);

    expect($batch->fresh()->stage())->toBeNull()
        ->and($batch->fresh()->stateLabel())->toBe('In transit')
        ->and($batch->fresh()->status->isChangeable())->toBeFalse();
});
