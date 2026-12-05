<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\CancelBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\ReceiveBatchUnitsAction;
use App\Actions\RejectBatchUnitsAction;
use App\Actions\ReturnBatchAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Services\BloodUnits\BatchProgression;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Support\Progression\Progression;
use App\Support\Progression\ProgressionState;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.12 (drafted, docs/agent-generated/batch-progression-paths.md) - the progression of a batch, from the sender's side and the
| receiver's: Created, Screen units, Hand to courier, Receive, or how it ended. A step the other facility does reads in the past
| tense while it waits; a step that did not happen is not shown.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->sender = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'ADMINISTRATOR');
    $this->peer = T::facility('Receiving Blood Bank');
    $this->receiver = T::staff(T::user(T::profile('Receiver', 'Staff')), $this->peer, 'ADMINISTRATOR');
});

function bpLine(Progression $progression): array
{
    return array_map(fn ($step): string => $step->label.' '.match ($step->state) {
        ProgressionState::Done => '✓',
        ProgressionState::Current => '●',
        default => '○',
    }, $progression->steps);
}

function bpNote(Progression $progression, string $label): ?string
{
    return collect($progression->steps)->first(fn ($step): bool => $step->label === $label)?->note;
}

function bpUnit(object $test, BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->sender, $status);
}

/** An open batch for the receiving facility, or for the given destination, with the units. */
function bpBatch(object $test, array $units, ?int $destination = null): BloodBatch
{
    return app(AddUnitsToBatchAction::class)->handle($test->sender, $destination ?? $test->peer->bsf_id, collect($units)->map->getKey()->all())['batch'];
}

function bpSent(object $test, array $units): BloodBatch
{
    return app(DispatchBatchAction::class)->handle(bpBatch($test, $units), $test->sender);
}

function bpSender(BloodBatch $batch): Progression
{
    return app(BatchProgression::class)->for($batch->fresh(), true);
}

function bpReceiver(BloodBatch $batch): Progression
{
    return app(BatchProgression::class)->for($batch->fresh(), false);
}

it('waits on the screening while a unit is not stored, then on the courier once all are, each side saying whose step it is (R4.2.10, R4.2.12)', function (): void {
    $screening = bpUnit($this, BloodUnitStatus::Quarantined);
    $stored = bpUnit($this);
    $batch = bpBatch($this, [$screening, $stored]);

    expect(bpLine(bpSender($batch)))->toBe(['Created ✓', 'Screen units ●', 'Hand to courier ○', 'Received ○'])
        ->and(bpNote(bpSender($batch), 'Screen units'))->toBe('1 of 2 still in screening')
        ->and(bpLine(bpReceiver($batch)))->toBe(['Created ✓', 'Screened ●', 'Handed to courier ○', 'Receive ○'])
        ->and(bpNote(bpReceiver($batch), 'Handed to courier'))->toBe('Waiting for the sender');

    $screening->update(['status' => BloodUnitStatus::Stored]);

    expect(bpLine(bpSender($batch)))->toBe(['Created ✓', 'Screened ✓', 'Hand to courier ●', 'Received ○'])
        ->and(bpNote(bpSender($batch), 'Received'))->toContain($this->peer->display_name)
        ->and(bpLine(bpReceiver($batch)))->toBe(['Created ✓', 'Screened ✓', 'Handed to courier ●', 'Receive ○']);
});

it('waits on the receipt while a courier has the batch, and counts what the receiver has taken in (R4.2.7, R4.2.12)', function (): void {
    $one = bpUnit($this);
    $two = bpUnit($this);
    $batch = bpSent($this, [$one, $two]);

    expect(bpLine(bpSender($batch)))->toBe(['Created ✓', 'Screened ✓', 'Handed to courier ✓', 'Received ●'])
        ->and(bpNote(bpSender($batch), 'Handed to courier'))->toContain('2 units')
        ->and(bpNote(bpSender($batch), 'Received'))->toContain('Waiting for')
        ->and(bpLine(bpReceiver($batch)))->toBe(['Created ✓', 'Screened ✓', 'Handed to courier ✓', 'Receive ●']);

    app(ReceiveBatchUnitsAction::class)->handle($batch, [$one->getKey()], $this->receiver);

    expect(bpNote(bpSender($batch), 'Received'))->toBe('1 of 2 received')
        ->and(bpNote(bpReceiver($batch), 'Receive'))->toBe('1 of 2 received');
});

it('ends a batch whose units were all received at Received (R4.2.7, R4.2.12)', function (): void {
    $one = bpUnit($this);
    $two = bpUnit($this);
    $batch = bpSent($this, [$one, $two]);
    app(ReceiveBatchUnitsAction::class)->handle($batch, [$one->getKey(), $two->getKey()], $this->receiver);

    $sender = bpSender($batch);

    expect(bpLine($sender))->toBe(['Created ✓', 'Screened ✓', 'Handed to courier ✓', 'Received ✓'])
        ->and(bpNote($sender, 'Received'))->toContain('2 of 2 received')
        ->and($sender->outcome['label'])->toBe('Received')
        ->and(bpLine(bpReceiver($batch)))->toBe(['Created ✓', 'Screened ✓', 'Handed to courier ✓', 'Received ✓']);
});

it('ends a returned batch at Returned, with a Received step only when some units were taken in before the return (R4.2.7, R4.2.12)', function (): void {
    $none = bpSent($this, [bpUnit($this), bpUnit($this), bpUnit($this)]);
    app(ReturnBatchAction::class)->handle($none, $this->sender);

    expect(bpLine(bpSender($none)))->toBe(['Created ✓', 'Screened ✓', 'Handed to courier ✓', 'Returned ✓'])
        ->and(bpNote(bpSender($none), 'Returned'))->toContain('3 units returned to stock')
        ->and(bpSender($none)->outcome['label'])->toBe('Returned');

    $first = bpUnit($this);
    $second = bpUnit($this);
    $some = bpSent($this, [$first, $second]);
    app(ReceiveBatchUnitsAction::class)->handle($some, [$first->getKey()], $this->receiver);
    app(ReturnBatchAction::class)->handle($some, $this->sender);

    expect(bpLine(bpSender($some)))->toBe(['Created ✓', 'Screened ✓', 'Handed to courier ✓', 'Received ✓', 'Returned ✓'])
        ->and(bpNote(bpSender($some), 'Received'))->toContain('1 of 2 received')
        ->and(bpNote(bpSender($some), 'Returned'))->toContain('1 unit returned to stock')
        ->and(bpNote(bpReceiver($some), 'Returned'))->toContain('1 unit returned to the sender')
        ->and(bpSender($some)->outcome['label'])->toBe('Returned');
});

it('ends a batch with no unit left before the courier at Cancelled, whether the sender cancelled it or the receiver turned every unit down (R4.2.10, R4.2.12)', function (): void {
    $cancelled = bpBatch($this, [bpUnit($this)]);
    app(CancelBatchAction::class)->handle($cancelled, $this->sender, 'No longer needed');

    $turnedDown = bpBatch($this, [bpUnit($this)]);
    app(RejectBatchUnitsAction::class)->handle($turnedDown, null, 'We have enough', $this->receiver);

    foreach ([$cancelled, $turnedDown] as $batch) {
        expect(bpLine(bpSender($batch)))->toBe(['Created ✓', 'Cancelled ✓'])
            ->and(bpLine(bpReceiver($batch)))->toBe(['Created ✓', 'Cancelled ✓'])
            ->and(bpSender($batch)->outcome['label'])->toBe('Cancelled');
    }
});

it('ends a batch for a facility outside the network at the handoff, with no receipt to wait for (R4.2.7, R4.2.12)', function (): void {
    $outside = T::unverifiedFacility();
    $batch = bpBatch($this, [bpUnit($this)], $outside->bsf_id);
    app(DispatchBatchAction::class)->handle($batch, $this->sender);

    $progression = bpSender($batch);

    expect(bpLine($progression))->toBe(['Created ✓', 'Screened ✓', 'Handed to courier ✓'])
        ->and(bpNote($progression, 'Handed to courier'))->toContain('Left the system')
        ->and($progression->outcome['label'])->toBe('Left the system');
});

it('keeps a unit that expires in transit in its batch until it is received, so what was handed over is what was received or returned (R4.2.7, R4.2.8, R4.2.12)', function (): void {
    $unit = bpUnit($this);
    $batch = bpSent($this, [$unit]);

    $unit->update(['expiration' => now()->subMinute()]);
    app(BloodUnitExpiry::class)->settle($unit->fresh());

    expect($unit->fresh()->batch_id)->toBe($batch->getKey())
        ->and($unit->fresh()->status)->toBe(BloodUnitStatus::InTransit);

    app(ReceiveBatchUnitsAction::class)->handle($batch, [$unit->getKey()], $this->receiver);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and(bpNote(bpSender($batch), 'Received'))->toContain('1 of 1 received');
});
