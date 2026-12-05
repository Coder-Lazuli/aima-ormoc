<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\CancelBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\MoveUnitsToBatchAction;
use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\RejectIncomingUnitAction;
use App\Actions\ReleaseUnitsFromBatchAction;
use App\Actions\ReturnBatchAction;
use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use App\Models\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, B149 (slice 1a) — what the sender does with a batch: release units from it, move them to another, hand it to the
| courier, and return it when delivery failed; and what the receiver's per-unit receipt and decline do to it meanwhile.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'STAFF');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->peerAdmin = T::staff(T::user(T::profile('Receiver', 'Blood')), $this->peer, 'ADMINISTRATOR');
});

function aUnit(object $test, BloodUnitStatus $status = BloodUnitStatus::Stored, array $overrides = []): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, $overrides);
}

/** A batch for the receiving facility holding the given units, made as staff would. */
function batchOf(object $test, array $units, ?int $destination = null): BloodBatch
{
    return app(AddUnitsToBatchAction::class)->handle($test->staff, $destination ?? $test->peer->bsf_id, collect($units)->map->getKey()->all())['batch'];
}

function notices(): int
{
    return Notification::query()->count();
}

// ---- release ----

it('releases units from an open batch: each is free stock again, with a reason on its entry, and the facility is told once', function (): void {
    $keep = aUnit($this);
    $out = aUnit($this);
    $batch = batchOf($this, [$keep, $out]);
    $before = notices();

    $released = app(ReleaseUnitsFromBatchAction::class)->handle($batch, [$out->getKey()], $this->staff, 'Needed here.');

    $entry = $out->fresh()->timeline()->where('action', BloodUnitAction::ReservationCleared)->sole();

    expect($released)->toHaveCount(1)
        ->and($out->fresh()->batch_id)->toBeNull()
        ->and($out->fresh()->destination_bsf_id)->toBeNull()
        ->and($entry->batch_id)->toBe($batch->getKey())
        ->and($entry->notes)->toBe('Needed here.')
        ->and($keep->fresh()->batch_id)->toBe($batch->getKey())
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Open)
        ->and($batch->timeline()->where('action', BloodBatchAction::UnitsRemoved)->sole()->details)->toBe(['units' => 1])
        ->and(notices())->toBe($before + 1);
});

it('cancels a batch whose last unit is released, and takes out a unit in screening or awaiting discard', function (): void {
    $screening = aUnit($this, BloodUnitStatus::Quarantined);
    $expired = aUnit($this);
    $batch = batchOf($this, [$screening, $expired]);
    $expired->update(['status' => BloodUnitStatus::ToDiscard->value]);

    app(ReleaseUnitsFromBatchAction::class)->handle($batch, [$screening->getKey(), $expired->getKey()], $this->staff, 'Not needed.');

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($batch->fresh()->closed_at)->not->toBeNull()
        ->and($batch->timeline()->pluck('action')->all())->toBe([BloodBatchAction::Created, BloodBatchAction::UnitsRemoved, BloodBatchAction::Cancelled])
        ->and($screening->fresh()->status)->toBe(BloodUnitStatus::Quarantined)
        ->and($screening->fresh()->batch_id)->toBeNull()
        ->and($expired->fresh()->batch_id)->toBeNull();
});

it('refuses to release without a reason, a unit that is not in the batch, or from a batch a courier has (R4.2.7)', function (): void {
    $unit = aUnit($this);
    $other = aUnit($this);
    $batch = batchOf($this, [$unit]);
    $release = app(ReleaseUnitsFromBatchAction::class);

    expect(fn () => $release->handle($batch, [$unit->getKey()], $this->staff, '  '))->toThrow(ValidationException::class, 'Say why')
        ->and(fn () => $release->handle($batch, [$other->getKey()], $this->staff, 'Why.'))->toThrow(ValidationException::class, 'in this batch');

    $batch->update(['status' => BloodBatchStatus::InTransit->value]);

    expect(fn () => $release->handle($batch, [$unit->getKey()], $this->staff, 'Why.'))->toThrow(ValidationException::class, 'courier');
    expect($unit->fresh()->batch_id)->toBe($batch->getKey());
});

// ---- move ----

it('moves units to another open batch of the same facility in one step, telling nobody', function (): void {
    $one = aUnit($this);
    $two = aUnit($this);
    $from = batchOf($this, [$one, $two]);
    $to = batchOf($this, [aUnit($this)]);
    $before = notices();

    $result = app(MoveUnitsToBatchAction::class)->handle($from, [$one->getKey()], $to, $this->staff);

    $entry = $one->fresh()->timeline()->where('action', BloodUnitAction::Moved)->sole();

    expect($result['moved'])->toHaveCount(1)
        ->and($one->fresh()->batch_id)->toBe($to->getKey())
        ->and($one->fresh()->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and($entry->batch_id)->toBe($to->getKey())
        ->and($from->fresh()->units()->count())->toBe(1)
        ->and($to->fresh()->units()->count())->toBe(2)
        ->and($from->timeline()->where('action', BloodBatchAction::UnitsRemoved)->sole()->details)->toBe(['units' => 1, 'moved_to' => $to->getKey()])
        ->and($to->timeline()->where('action', BloodBatchAction::UnitsAdded)->sole()->details)->toBe(['units' => 1, 'moved_from' => $from->getKey()])
        ->and(notices())->toBe($before);
});

it('moves units to a new batch for the same facility when none is chosen, and cancels the batch it emptied', function (): void {
    $unit = aUnit($this);
    $from = batchOf($this, [$unit]);

    $result = app(MoveUnitsToBatchAction::class)->handle($from, [$unit->getKey()], null, $this->staff);

    expect($result['to']->is($from))->toBeFalse()
        ->and($result['to']->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and($result['to']->status)->toBe(BloodBatchStatus::Open)
        ->and($unit->fresh()->batch_id)->toBe($result['to']->getKey())
        ->and($from->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($result['to']->timeline()->sole()->action)->toBe(BloodBatchAction::Created);
});

it('moves units to another facility\'s batch: the old facility is told they are withdrawn, the new one that units are coming', function (): void {
    $third = T::facility('Third Blood Bank');
    T::staff(T::user(T::profile('Third', 'Blood')), $third, 'STAFF');
    $unit = aUnit($this);
    $from = batchOf($this, [$unit, aUnit($this)]);
    $to = batchOf($this, [aUnit($this)], $third->bsf_id);
    $before = notices();

    app(MoveUnitsToBatchAction::class)->handle($from, [$unit->getKey()], $to, $this->staff);

    expect($unit->fresh()->destination_bsf_id)->toBe($third->bsf_id)
        ->and(notices())->toBe($before + 2)
        ->and(Notification::query()->whereHas('type', fn ($type) => $type->where('code', 'INCOMING_UNIT_WITHDRAWN'))->count())->toBe(1)
        // R6.1 (B169): the withdrawn notice names the batch the units left, so it opens that batch.
        ->and(Notification::query()->whereHas('type', fn ($type) => $type->where('code', 'INCOMING_UNIT_WITHDRAWN'))->sole()->notification['blood_batch_id'])->toBe($from->getKey())
        ->and(Notification::query()->whereHas('type', fn ($type) => $type->where('code', 'INCOMING_UNIT_RESERVED'))->count())->toBe(3);
});

it('refuses to move to the same batch, to one a courier has, to another sender\'s, or units that are not in the batch', function (): void {
    $unit = aUnit($this);
    $from = batchOf($this, [$unit]);
    $to = batchOf($this, [aUnit($this)]);
    $move = app(MoveUnitsToBatchAction::class);

    expect(fn () => $move->handle($from, [$unit->getKey()], $from, $this->staff))->toThrow(ValidationException::class, 'another batch')
        ->and(fn () => $move->handle($from, [aUnit($this)->getKey()], $to, $this->staff))->toThrow(ValidationException::class, 'in this batch');

    $to->update(['status' => BloodBatchStatus::InTransit->value]);

    expect(fn () => $move->handle($from, [$unit->getKey()], $to, $this->staff))->toThrow(ValidationException::class, 'courier');

    $stranger = T::staff(T::user(T::profile('Stranger', 'Clerk')), $this->peer, 'STAFF');

    expect(fn () => $move->handle($from, [$unit->getKey()], null, $stranger))->toThrow(AuthorizationException::class);
});

it('does not move a unit past its expiration into another batch: it is held for discard first (R4.2.8)', function (): void {
    $expired = aUnit($this);
    $from = batchOf($this, [$expired, aUnit($this)]);
    $to = batchOf($this, [aUnit($this)]);
    $expired->update(['expiration' => now()->subHour()]);

    expect(fn () => app(MoveUnitsToBatchAction::class)->handle($from, [$expired->getKey()], $to, $this->staff))->toThrow(ValidationException::class);

    expect($expired->fresh())->status->toBe(BloodUnitStatus::ToDiscard)->batch_id->toBeNull()
        ->and($to->fresh()->units()->count())->toBe(1);
});

// ---- dispatch ----

it('hands the whole batch to the courier: each unit is in transit with its snapshot and an entry naming the batch', function (): void {
    $one = aUnit($this);
    $two = aUnit($this);
    $batch = batchOf($this, [$one, $two]);

    $sent = app(DispatchBatchAction::class)->handle($batch, $this->staff, notes: 'Courier: Ana.');

    expect($sent->status)->toBe(BloodBatchStatus::InTransit)
        ->and($sent->dispatched_at)->not->toBeNull()
        ->and($sent->dispatched_by)->toBe($this->staff->getKey())
        ->and($sent->timeline()->where('action', BloodBatchAction::Dispatched)->sole()->details)->toBe(['units' => 2])
        ->and(BloodUnitCustodySnapshot::query()->whereIn('blood_id', [$one->getKey(), $two->getKey()])->count())->toBe(2);

    foreach ([$one, $two] as $unit) {
        $unit = $unit->fresh();
        $entry = $unit->timeline()->where('action', BloodUnitAction::Transferred)->sole();

        expect($unit->status)->toBe(BloodUnitStatus::InTransit)
            ->and($unit->batch_id)->toBe($batch->getKey())
            ->and($entry->batch_id)->toBe($batch->getKey())
            ->and($entry->notes)->toBe('Courier: Ana.')
            // Custody moves only when the receiver confirms.
            ->and($unit->kept_by_verified_bsf)->toBe($this->bank->getKey());
    }

    // After the courier has it, nothing can be added.
    expect(fn () => app(AddUnitsToBatchAction::class)->handle($this->staff, $this->peer->bsf_id, [aUnit($this)->getKey()], into: $batch))
        ->toThrow(ValidationException::class);
});

it('refuses to hand over a batch with a unit still in screening, or one no longer in stock, and names them (R4.2.10)', function (): void {
    $stored = aUnit($this);
    $screening = aUnit($this, BloodUnitStatus::Quarantined);
    $batch = batchOf($this, [$stored, $screening]);

    expect(fn () => app(DispatchBatchAction::class)->handle($batch, $this->staff))->toThrow(ValidationException::class, 'still in screening');

    // Released, the rest can go.
    app(ReleaseUnitsFromBatchAction::class)->handle($batch, [$screening->getKey()], $this->staff, 'Not ready.');
    $stored->update(['status' => BloodUnitStatus::ToDiscard->value]);

    expect(fn () => app(DispatchBatchAction::class)->handle($batch->fresh(), $this->staff))->toThrow(ValidationException::class, 'no longer in stock');

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Open)
        ->and($stored->fresh()->status)->toBe(BloodUnitStatus::ToDiscard);
});

it('refuses an empty batch, a suspended facility, another facility\'s batch and one already with a courier', function (): void {
    $unit = aUnit($this);
    $batch = batchOf($this, [$unit]);
    $dispatch = app(DispatchBatchAction::class);

    $stranger = T::staff(T::user(T::profile('Stranger', 'Clerk')), $this->peer, 'STAFF');
    expect(fn () => $dispatch->handle($batch, $stranger))->toThrow(AuthorizationException::class);

    DB::table('bsf_verified')->where('id', $this->peer->getKey())->update(['status' => BsfStatus::Suspended->value]);
    expect(fn () => $dispatch->handle($batch, $this->staff))->toThrow(ValidationException::class, 'suspended');
    DB::table('bsf_verified')->where('id', $this->peer->getKey())->update(['status' => BsfStatus::Active->value]);

    $dispatch->handle($batch, $this->staff);
    expect(fn () => $dispatch->handle($batch->fresh(), $this->staff))->toThrow(ValidationException::class, 'courier');

    $empty = BloodBatch::query()->create([
        'id' => (string) Str::uuid(), 'from_verified_bsf_id' => $this->bank->getKey(), 'target_kind' => 'FACILITY',
        'destination_bsf_id' => $this->peer->bsf_id, 'status' => 'OPEN', 'created_by' => $this->staff->getKey(), 'updated_by' => $this->staff->getKey(),
    ]);
    expect(fn () => $dispatch->handle($empty, $this->staff))->toThrow(ValidationException::class, 'no unit');
});

it('closes the batch at the handoff to an unverified facility, whose units leave the verified network', function (): void {
    $outside = T::unverifiedFacility();
    $unit = aUnit($this);
    $batch = batchOf($this, [$unit], $outside->bsf_id);

    $sent = app(DispatchBatchAction::class)->handle($batch, $this->staff);

    expect($sent->status)->toBe(BloodBatchStatus::Closed)
        ->and($sent->closed_at)->not->toBeNull()
        ->and($sent->timeline()->pluck('action')->all())->toBe([BloodBatchAction::Created, BloodBatchAction::Dispatched, BloodBatchAction::Closed])
        ->and($unit->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem);
});

// ---- return ----

it('returns a batch whose delivery failed: the units are stored again and free, the batch is closed and the facility told', function (): void {
    $one = aUnit($this);
    $two = aUnit($this);
    $batch = app(DispatchBatchAction::class)->handle(batchOf($this, [$one, $two]), $this->staff);
    $before = notices();

    $returned = app(ReturnBatchAction::class)->handle($batch, $this->staff, notes: 'Road closed.');

    expect($returned->status)->toBe(BloodBatchStatus::Closed)
        ->and($returned->timeline()->where('action', BloodBatchAction::Returned)->sole()->details)->toBe(['units' => 2])
        ->and(notices())->toBe($before + 1);

    foreach ([$one, $two] as $unit) {
        $unit = $unit->fresh();

        expect($unit->status)->toBe(BloodUnitStatus::Stored)
            ->and($unit->batch_id)->toBeNull()
            ->and($unit->destination_bsf_id)->toBeNull()
            ->and($unit->kept_by_verified_bsf)->toBe($this->bank->getKey())
            ->and($unit->timeline()->where('action', BloodUnitAction::Stored)->where('notes', 'Road closed.')->count())->toBe(1);
    }

    // Free stock again: the units can go in a new batch.
    expect(batchOf($this, [$one])->units()->count())->toBe(1);
});

it('holds for discard a unit that expired in transit as soon as the batch comes back, its entry dated at its expiration (R4.2.7, R4.2.8)', function (): void {
    $fresh = aUnit($this);
    $expired = aUnit($this);
    $batch = app(DispatchBatchAction::class)->handle(batchOf($this, [$fresh, $expired]), $this->staff);
    $dueAt = now()->subHour()->startOfMinute();
    $expired->update(['expiration' => $dueAt]);

    app(ReturnBatchAction::class)->handle($batch, $this->staff);

    $entry = $expired->fresh()->timeline()->where('action', BloodUnitAction::Expired)->sole();

    expect($expired->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($expired->fresh()->batch_id)->toBeNull()
        ->and($entry->occured_at->equalTo($dueAt))->toBeTrue()
        ->and($fresh->fresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('returns only a batch a courier has', function (): void {
    $batch = batchOf($this, [aUnit($this)]);

    expect(fn () => app(ReturnBatchAction::class)->handle($batch, $this->staff))->toThrow(ValidationException::class, 'courier does not have');
});

// ---- the receiver's per-unit steps, until the batch is received as one ----

it('lets the receiving facility take the units one by one: each leaves the batch, and the batch closes when none is left', function (): void {
    $one = aUnit($this);
    $two = aUnit($this);
    $batch = app(DispatchBatchAction::class)->handle(batchOf($this, [$one, $two]), $this->staff);
    $receive = app(ReceiveTransferredUnitAction::class);

    $receive->handle($one->fresh(), $this->peer, $this->peerAdmin);

    expect($one->fresh()->batch_id)->toBeNull()
        ->and($one->fresh()->kept_by_verified_bsf)->toBe($this->peer->getKey())
        ->and($one->fresh()->timeline()->where('action', BloodUnitAction::Stored)->where('batch_id', $batch->getKey())->count())->toBe(1)
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::InTransit);

    $receive->handle($two->fresh(), $this->peer, $this->peerAdmin);

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Closed)
        ->and($batch->timeline()->pluck('action')->last())->toBe(BloodBatchAction::Closed);
});

it('takes a unit out of its batch when the receiving facility declines it before pickup, and cancels an emptied batch', function (): void {
    $one = aUnit($this);
    $two = aUnit($this);
    $batch = batchOf($this, [$one, $two]);
    $reject = app(RejectIncomingUnitAction::class);

    $reject->handle($one->fresh(), 'No fridge space.', $this->peerAdmin);

    expect($one->fresh()->batch_id)->toBeNull()
        ->and($one->fresh()->destination_bsf_id)->toBeNull()
        ->and($one->fresh()->timeline()->where('action', BloodUnitAction::ReservationCleared)->where('batch_id', $batch->getKey())->count())->toBe(1)
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Open);

    $reject->handle($two->fresh(), 'No fridge space.', $this->peerAdmin);

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled);
});

// ---- cancel ----

it('cancels an open batch: every unit is released and free again, the batch is cancelled and the facility is told once, with the reason (R4.2.10)', function (): void {
    $one = aUnit($this);
    $two = aUnit($this);
    $batch = batchOf($this, [$one, $two]);
    $before = Notification::query()->whereHas('type', fn ($type) => $type->where('code', 'INCOMING_UNIT_WITHDRAWN'))->count();

    expect(fn () => app(CancelBatchAction::class)->handle($batch, $this->staff, '  '))->toThrow(ValidationException::class, 'Say why');

    $result = app(CancelBatchAction::class)->handle($batch->fresh(), $this->staff, 'Not needed any more.');

    expect($result->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($one->fresh()->batch_id)->toBeNull()
        ->and($two->fresh()->batch_id)->toBeNull()
        ->and($one->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and(Notification::query()->whereHas('type', fn ($type) => $type->where('code', 'INCOMING_UNIT_WITHDRAWN'))->count())->toBe($before + 1);

    // An ended batch cannot be cancelled again.
    expect(fn () => app(CancelBatchAction::class)->handle($batch->fresh(), $this->staff, 'Again.'))->toThrow(ValidationException::class, 'ended');
});

it('does not cancel a batch a courier has: it is returned to stock instead (R4.2.10)', function (): void {
    $batch = app(DispatchBatchAction::class)->handle(batchOf($this, [aUnit($this)]), $this->staff);

    expect(fn () => app(CancelBatchAction::class)->handle($batch->fresh(), $this->staff, 'Too late.'))->toThrow(ValidationException::class, 'return it to stock');

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::InTransit);
});
