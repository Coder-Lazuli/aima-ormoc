<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\ReceiveBatchUnitsAction;
use App\Actions\RejectBatchUnitsAction;
use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\Notification;
use App\Services\BloodUnits\BatchHistory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, B149 (slice 1b) — what the receiving facility does with a batch: take in, by scanning, the units a courier has
| brought, and turn units down before a courier has them. The sender is told once for a turn-down; units not scanned stay in
| transit, and the batch ends when none is left.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->sender = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'STAFF');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->peerStaff = T::staff(T::user(T::profile('Receiver', 'Staff')), $this->peer, 'STAFF');
    $this->peerAdmin = T::staff(T::user(T::profile('Receiver', 'Admin')), $this->peer, 'ADMINISTRATOR');
});

function inbUnit(object $test, BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->sender, $status);
}

/** An open batch for the receiving facility with the given units. */
function inbBatch(object $test, array $units): BloodBatch
{
    return app(AddUnitsToBatchAction::class)->handle($test->sender, $test->peer->bsf_id, collect($units)->map->getKey()->all())['batch'];
}

/** The same batch, handed to the courier. */
function inbSent(object $test, array $units): BloodBatch
{
    return app(DispatchBatchAction::class)->handle(inbBatch($test, $units), $test->sender);
}

function inbNotices(string $code): int
{
    return Notification::query()->whereHas('type', fn ($type) => $type->where('code', $code))->count();
}

// ---- receive ----

it('takes in the scanned units of a batch a courier has: custody moves, each leaves the batch, the others stay in transit', function (): void {
    $one = inbUnit($this);
    $two = inbUnit($this);
    $batch = inbSent($this, [$one, $two]);

    $result = app(ReceiveBatchUnitsAction::class)->handle($batch, [$one->getKey()], $this->peerStaff, 'Arrived cold.');

    $entry = $one->fresh()->timeline()->where('action', BloodUnitAction::Stored)->where('batch_id', $batch->getKey())->sole();

    expect($result['received'])->toHaveCount(1)
        ->and($result['refused'])->toBe([])
        ->and($one->fresh()->kept_by_verified_bsf)->toBe($this->peer->getKey())
        ->and($one->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($one->fresh()->batch_id)->toBeNull()
        ->and($one->fresh()->destination_bsf_id)->toBeNull()
        ->and($entry->notes)->toBe('Arrived cold.')
        // The one not scanned is still with the courier, and the batch is still on its way.
        ->and($two->fresh()->status)->toBe(BloodUnitStatus::InTransit)
        ->and($two->fresh()->batch_id)->toBe($batch->getKey())
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::InTransit);
});

it('shows the sender what the receiver did to its units without the receiver\'s staff or notes (R7.4)', function (): void {
    $one = inbUnit($this);
    $batch = inbSent($this, [$one]);

    app(ReceiveBatchUnitsAction::class)->handle($batch, [$one->getKey()], $this->peerStaff, 'Arrived warm, bag leaking.');

    $history = app(BatchHistory::class);
    $batch = $batch->fresh();
    $entries = $history->query($batch, true)->get();
    $received = $entries->first(fn ($entry): bool => $history->label($entry) === BloodUnitAction::Stored->getLabel());
    $dispatched = $entries->first(fn ($entry): bool => $history->label($entry) === BloodBatchAction::Dispatched->getLabel());

    expect($received)->not->toBeNull()
        ->and($history->author($batch, $received, true))->toBeNull()
        ->and($history->notes($batch, $received, true))->toBeNull()
        // What the sender wrote itself is still named.
        ->and($history->author($batch, $dispatched, true))->not->toBeNull();

    // The receiving facility reads only the batch's own events: no unit entry, no name, no note.
    $theirs = $history->query($batch, false)->get();

    expect($theirs->where('kind', 1))->toHaveCount(0)
        ->and($history->author($batch, $theirs->first(), false))->toBeNull()
        ->and($history->notes($batch, $theirs->first(), false))->toBeNull();
});

it('closes the batch when its last unit is received', function (): void {
    $one = inbUnit($this);
    $two = inbUnit($this);
    $batch = inbSent($this, [$one, $two]);
    $receive = app(ReceiveBatchUnitsAction::class);

    $receive->handle($batch, [$one->getKey()], $this->peerStaff);
    $receive->handle($batch->fresh(), [$two->getKey()], $this->peerStaff);

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Closed)
        ->and($batch->fresh()->closed_at)->not->toBeNull()
        ->and($batch->timeline()->pluck('action')->last())->toBe(BloodBatchAction::Closed);
});

it('names a scan that is not a unit of the batch or not with the courier, and receives the rest', function (): void {
    $one = inbUnit($this);
    $other = inbUnit($this);
    $batch = inbSent($this, [$one]);

    $result = app(ReceiveBatchUnitsAction::class)->handle($batch, [$one->getKey(), $other->getKey(), 'no-such-unit'], $this->peerStaff);

    expect($result['received']->pluck('serial_number')->all())->toBe([$one->getKey()])
        ->and($result['refused'])->toBe([$other->getKey() => 'Not in this batch.', 'no-such-unit' => 'Not in this batch.'])
        ->and($other->fresh()->kept_by_verified_bsf)->toBe($this->bank->getKey());
});

it('refuses to receive when nothing scanned can be, from a batch no courier has, or from another facility', function (): void {
    $unit = inbUnit($this);
    $open = inbBatch($this, [$unit]);
    $receive = app(ReceiveBatchUnitsAction::class);

    // Not yet with a courier: nothing to receive.
    expect(fn () => $receive->handle($open, [$unit->getKey()], $this->peerStaff))->toThrow(ValidationException::class, 'courier does not have');

    $sent = app(DispatchBatchAction::class)->handle($open, $this->sender);

    // Nothing scanned is in the batch.
    expect(fn () => $receive->handle($sent, ['no-such-unit'], $this->peerStaff))->toThrow(ValidationException::class, 'Not in this batch');
    expect(fn () => $receive->handle($sent, [], $this->peerStaff))->toThrow(ValidationException::class, 'Scan at least one');

    // Only the facility the batch is for may take it in; not the sender, not a third.
    expect(fn () => $receive->handle($sent, [$unit->getKey()], $this->sender))->toThrow(AuthorizationException::class);

    $third = T::staff(T::user(T::profile('Third', 'Staff')), T::facility('Third Blood Bank'), 'STAFF');
    expect(fn () => $receive->handle($sent, [$unit->getKey()], $third))->toThrow(AuthorizationException::class);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::InTransit);
});

// ---- turn down ----

it('turns units of an open batch down with a reason: they are free stock at the sender, which is told once', function (): void {
    $one = inbUnit($this);
    $two = inbUnit($this);
    $keep = inbUnit($this);
    $batch = inbBatch($this, [$one, $two, $keep]);
    $before = inbNotices('INCOMING_UNIT_REJECTED');

    $units = app(RejectBatchUnitsAction::class)->handle($batch, [$one->getKey(), $two->getKey()], 'No fridge space.', $this->peerAdmin);

    expect($units)->toHaveCount(2)
        ->and(inbNotices('INCOMING_UNIT_REJECTED'))->toBe($before + 1)
        // R6.1 (B169): the notice names the batch, so the sender's click opens it.
        ->and(Notification::query()->whereHas('type', fn ($type) => $type->where('code', 'INCOMING_UNIT_REJECTED'))->latest('id')->first()->notification['blood_batch_id'])->toBe($batch->getKey())
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Open)
        ->and($batch->fresh()->units()->count())->toBe(1);

    foreach ([$one, $two] as $unit) {
        $unit = $unit->fresh();
        $entry = $unit->timeline()->where('action', BloodUnitAction::ReservationCleared)->sole();

        expect($unit->batch_id)->toBeNull()
            ->and($unit->destination_bsf_id)->toBeNull()
            ->and($unit->kept_by_verified_bsf)->toBe($this->bank->getKey())
            ->and($entry->batch_id)->toBe($batch->getKey())
            ->and($entry->notes)->toBe('No fridge space.');
    }

    // The sender's log names no one of the receiving facility.
    $removed = $batch->timeline()->where('action', BloodBatchAction::UnitsRemoved)->sole();

    expect($removed->recorded_by)->toBeNull()
        ->and($removed->details)->toBe(['units' => 2, 'declined' => true])
        ->and($removed->notes)->toBe('No fridge space.');
});

it('turns every unit down, a unit still in screening included, and the emptied batch is cancelled', function (): void {
    $stored = inbUnit($this);
    $screening = inbUnit($this, BloodUnitStatus::Quarantined);
    $batch = inbBatch($this, [$stored, $screening]);

    app(RejectBatchUnitsAction::class)->handle($batch, null, 'Not needed any more.', $this->peerAdmin);

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($batch->timeline()->pluck('action')->all())->toBe([BloodBatchAction::Created, BloodBatchAction::UnitsRemoved, BloodBatchAction::Cancelled])
        ->and($screening->fresh()->status)->toBe(BloodUnitStatus::Quarantined)
        ->and($screening->fresh()->batch_id)->toBeNull();
});

it('refuses to turn units down without a reason, by plain staff, once a courier has the batch, or for units not in it', function (): void {
    $unit = inbUnit($this);
    $batch = inbBatch($this, [$unit]);
    $reject = app(RejectBatchUnitsAction::class);

    expect(fn () => $reject->handle($batch, null, '  ', $this->peerAdmin))->toThrow(ValidationException::class, 'Say why')
        ->and(fn () => $reject->handle($batch, null, 'Why.', $this->peerStaff))->toThrow(AuthorizationException::class)
        ->and(fn () => $reject->handle($batch, null, 'Why.', $this->sender))->toThrow(AuthorizationException::class)
        ->and(fn () => $reject->handle($batch, [inbUnit($this)->getKey()], 'Why.', $this->peerAdmin))->toThrow(ValidationException::class, 'in this batch');

    $sent = app(DispatchBatchAction::class)->handle($batch, $this->sender);

    expect(fn () => $reject->handle($sent, null, 'Why.', $this->peerAdmin))->toThrow(ValidationException::class, 'courier has this batch');
    expect($unit->fresh()->batch_id)->toBe($batch->getKey());
});

it('turns down all or nothing: a unit that cannot be turned down stops the whole action', function (): void {
    $one = inbUnit($this);
    $two = inbUnit($this);
    $batch = inbBatch($this, [$one, $two]);
    $two->update(['status' => BloodUnitStatus::ToDiscard->value]);

    expect(fn () => app(RejectBatchUnitsAction::class)->handle($batch, null, 'Why.', $this->peerAdmin))->toThrow(ValidationException::class);

    expect($one->fresh()->batch_id)->toBe($batch->getKey())
        ->and($batch->timeline()->where('action', BloodBatchAction::UnitsRemoved)->count())->toBe(0);
});
