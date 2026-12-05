<?php

use App\Actions\DispatchBatchAction;
use App\Actions\LinkUnitsToRequestAction;
use App\Actions\MoveUnitsToBatchAction;
use App\Actions\ReceiveBatchUnitsAction;
use App\Actions\RejectBatchUnitsAction;
use App\Actions\ReleaseLinkedUnitAction;
use App\Actions\ReleaseUnitsFromBatchAction;
use App\Actions\ReturnBatchAction;
use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Models\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, R5.2, B149 (slice 2) — linking scanned units to a blood request from its page: an own request takes them straight
| onto its slots, another facility's takes them in a batch with that request as its target, set aside for the requester. The
| batch is handed over, received, returned or released like any other, and its slots follow.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->sender = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'STAFF');
    $this->peer = T::facility('Requesting Blood Bank');
    $this->peerAdmin = T::staff(T::user(T::profile('Requester', 'Admin')), $this->peer, 'ADMINISTRATOR');
    $this->peerStaff = T::staff(T::user(T::profile('Requester', 'Staff')), $this->peer, 'STAFF');

    // The requester's published request for O+: two whole-blood slots and one packed-cell slot.
    $this->request = T::request($this->peer, $this->peerAdmin, 'O', 'POSITIVE', published: true);
    $this->wb1 = T::requestUnit($this->request, 'WHOLE_BLOOD');
    $this->wb2 = T::requestUnit($this->request, 'WHOLE_BLOOD');
    $this->rbc = T::requestUnit($this->request, 'PACKED_RBC');

    $this->link = app(LinkUnitsToRequestAction::class);
});

function lnkUnit(object $test, array $overrides = [], string $component = 'WHOLE_BLOOD', ?BloodUnitStatus $status = null): BloodUnit
{
    return T::unit($test->bank, $test->sender, $status ?? BloodUnitStatus::Stored, $overrides, $component);
}

function lnkNotices(string $code): int
{
    return Notification::query()->whereHas('type', fn ($type) => $type->where('code', $code))->count();
}

it('links units to another facility\'s request in a batch with the request as its target, each to the first open slot of its component', function (): void {
    $one = lnkUnit($this);
    $two = lnkUnit($this);
    $cells = lnkUnit($this, component: 'PACKED_RBC');

    $result = $this->link->handle($this->sender, $this->request, [$one->getKey(), $two->getKey(), $cells->getKey()], notes: 'For the ward.');
    $batch = $result['batch'];

    expect($batch->target_kind)->toBe(BloodBatchTarget::Request)
        ->and($batch->request_id)->toBe($this->request->getKey())
        ->and($batch->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and($batch->from_verified_bsf_id)->toBe($this->bank->getKey())
        ->and($batch->status)->toBe(BloodBatchStatus::Open)
        ->and($result['linked'])->toHaveCount(3)
        ->and($result['refused'])->toBe([])
        // Oldest slot first, by component.
        ->and($one->fresh()->request_unit_id)->toBe($this->wb1->getKey())
        ->and($two->fresh()->request_unit_id)->toBe($this->wb2->getKey())
        ->and($cells->fresh()->request_unit_id)->toBe($this->rbc->getKey())
        ->and($this->wb1->fresh()->status)->toBe(RequestUnitStatus::ReadyForPickup);

    foreach ([$one, $two, $cells] as $unit) {
        $unit = $unit->fresh();
        $entry = $unit->timeline()->where('action', BloodUnitAction::Reserved)->sole();

        expect($unit->batch_id)->toBe($batch->getKey())
            ->and($unit->destination_bsf_id)->toBe($this->peer->bsf_id)
            ->and($entry->batch_id)->toBe($batch->getKey())
            ->and($entry->notes)->toBe('For the ward.');
    }

    // One notice for the whole submit, not one a unit; and the batch's own entry.
    expect(lnkNotices('INCOMING_UNIT_RESERVED'))->toBe(1)
        ->and($batch->timeline()->sole()->action)->toBe(BloodBatchAction::Created)
        ->and($batch->timeline()->sole()->details)->toBe(['units' => 3]);
});

it('puts the units of an own request straight on its slots, on site, with no batch and no notice', function (): void {
    $mine = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);
    $before = lnkNotices('INCOMING_UNIT_RESERVED');

    $result = $this->link->handle($this->peerStaff, $this->request, [$mine->getKey()]);

    expect($result['batch'])->toBeNull()
        ->and($result['linked'])->toHaveCount(1)
        ->and($mine->fresh()->request_unit_id)->toBe($this->wb1->getKey())
        ->and($mine->fresh()->batch_id)->toBeNull()
        ->and($mine->fresh()->destination_bsf_id)->toBeNull()
        ->and($this->wb1->fresh()->status)->toBe(RequestUnitStatus::OnSite)
        ->and(BloodBatch::query()->count())->toBe(0)
        ->and(lnkNotices('INCOMING_UNIT_RESERVED'))->toBe($before);
});

it('refuses more units of a component than the request has open slots for, a unit of another blood type, and names each', function (): void {
    $one = lnkUnit($this);
    $two = lnkUnit($this);
    $three = lnkUnit($this);
    $wrong = lnkUnit($this, ['type' => 'A']);

    $result = $this->link->handle($this->sender, $this->request, [$one->getKey(), $two->getKey(), $three->getKey(), $wrong->getKey()]);

    expect($result['linked']->pluck('serial_number')->all())->toBe([$one->getKey(), $two->getKey()])
        ->and($result['refused'])->toBe([
            $three->getKey() => 'The request has no open slot for this component.',
            $wrong->getKey() => 'Not the request\'s blood type.',
        ]);
});

it('refuses a unit still in screening, expired, already in a batch or reserved, another facility\'s, and one that failed crossmatching', function (): void {
    $screening = lnkUnit($this, status: BloodUnitStatus::Quarantined);
    $expired = lnkUnit($this, ['expiration' => now()->subDay()]);
    $reserved = lnkUnit($this, ['destination_bsf_id' => T::facility('Third Blood Bank')->bsf_id]);
    $failed = lnkUnit($this);
    BloodUnitTimeline::query()->create([
        'blood_id' => $failed->getKey(), 'request_id' => $this->request->getKey(), 'patient_id' => $this->request->patient_id, 'action' => BloodUnitAction::FailedCrossmatching,
        'bsf_verified_id_at_time' => $this->bank->getKey(), 'description' => 'Failed.', 'occured_at' => now(),
    ]);
    $theirs = T::unit($this->peer, $this->peerStaff, BloodUnitStatus::Stored);
    $ok = lnkUnit($this);

    $result = $this->link->handle($this->sender, $this->request, [$screening->getKey(), $expired->getKey(), $reserved->getKey(), $failed->getKey(), $theirs->getKey(), $ok->getKey()]);

    expect($result['linked']->pluck('serial_number')->all())->toBe([$ok->getKey()])
        ->and($result['refused'])->toBe([
            $screening->getKey() => 'Still in screening: it can be linked to a request once it is stored.',
            $expired->getKey() => 'Past its expiration.',
            $reserved->getKey() => 'Already in batch '.$reserved->fresh()->batch->reference().'.',
            $failed->getKey() => 'Failed crossmatching with this request\'s patient, so it cannot be linked to any of their requests.',
            $theirs->getKey() => 'Not found among the units this facility holds.',
        ]);
});

it('creates nothing when no unit passes, and refuses a request that cannot take units', function (): void {
    $expired = lnkUnit($this, ['expiration' => now()->subDay()]);

    expect(fn () => $this->link->handle($this->sender, $this->request, [$expired->getKey()]))->toThrow(ValidationException::class, 'Past its expiration');
    expect(BloodBatch::query()->count())->toBe(0);

    $unit = lnkUnit($this);

    // An unpublished request of another facility is not one this facility can act on.
    $private = T::request($this->peer, $this->peerAdmin, 'O', 'POSITIVE');
    T::requestUnit($private, 'WHOLE_BLOOD');
    expect(fn () => $this->link->handle($this->sender, $private, [$unit->getKey()]))->toThrow(ValidationException::class, 'not one your facility can act on');

    // A paper request is filled only by the donation or earmark that made it.
    $paper = T::request($this->peer, $this->peerAdmin, 'O', 'POSITIVE', published: true, forUnverifiedFacility: T::unverifiedFacility());
    T::requestUnit($paper, 'WHOLE_BLOOD');
    expect(fn () => $this->link->handle($this->sender, $paper, [$unit->getKey()]))->toThrow(ValidationException::class);

    // A suspended requester gets nothing new.
    DB::table('bsf_verified')->where('id', $this->peer->getKey())->update(['status' => BsfStatus::Suspended->value]);
    expect(fn () => $this->link->handle($this->sender, $this->request->fresh(), [$unit->getKey()]))->toThrow(ValidationException::class, 'suspended');

    expect($unit->fresh()->batch_id)->toBeNull();
});

it('adds to an open batch for the same request, and refuses a batch for another request', function (): void {
    $first = lnkUnit($this);
    $batch = $this->link->handle($this->sender, $this->request, [$first->getKey()])['batch'];
    $more = lnkUnit($this);

    $result = $this->link->handle($this->sender, $this->request, [$more->getKey()], into: $batch);

    expect($result['batch']->is($batch))->toBeTrue()
        ->and($batch->fresh()->units()->count())->toBe(2)
        ->and($more->fresh()->request_unit_id)->toBe($this->wb2->getKey())
        ->and($batch->timeline()->pluck('action')->all())->toBe([BloodBatchAction::Created, BloodBatchAction::UnitsAdded]);

    $other = T::request($this->peer, $this->peerAdmin, 'O', 'POSITIVE', published: true);
    T::requestUnit($other, 'WHOLE_BLOOD');
    $another = lnkUnit($this);

    expect(fn () => $this->link->handle($this->sender, $other, [$another->getKey()], into: $batch))->toThrow(ValidationException::class, 'another request');
});

it('moves the slots with the batch: in transit when the courier has it, on site when the requester receives the units', function (): void {
    $one = lnkUnit($this);
    $batch = $this->link->handle($this->sender, $this->request, [$one->getKey()])['batch'];

    app(DispatchBatchAction::class)->handle($batch, $this->sender);

    expect($this->wb1->fresh()->status)->toBe(RequestUnitStatus::InTransit);

    app(ReceiveBatchUnitsAction::class)->handle($batch->fresh(), [$one->getKey()], $this->peerStaff);

    expect($this->wb1->fresh()->status)->toBe(RequestUnitStatus::OnSite)
        ->and($one->fresh()->kept_by_verified_bsf)->toBe($this->peer->getKey())
        ->and($one->fresh()->batch_id)->toBeNull()
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Closed);
});

it('returns a request batch whose delivery failed: the units come off the request, free, and the slots reopen', function (): void {
    $one = lnkUnit($this);
    $batch = app(DispatchBatchAction::class)->handle($this->link->handle($this->sender, $this->request, [$one->getKey()])['batch'], $this->sender);
    $before = lnkNotices('INCOMING_UNIT_WITHDRAWN');

    $returned = app(ReturnBatchAction::class)->handle($batch, $this->sender, notes: 'Road closed.');

    $unit = $one->fresh();

    expect($returned->status)->toBe(BloodBatchStatus::Closed)
        ->and($unit->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->batch_id)->toBeNull()
        ->and($unit->request_unit_id)->toBeNull()
        ->and($unit->destination_bsf_id)->toBeNull()
        ->and($this->wb1->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and(lnkNotices('INCOMING_UNIT_WITHDRAWN'))->toBe($before + 1)
        // Returned is the batch's one closing entry: the last unit coming off its slot does not close it first.
        ->and($returned->timeline()->pluck('action')->all())->toBe([BloodBatchAction::Created, BloodBatchAction::Dispatched, BloodBatchAction::Returned]);
});

it('releases units from an open request batch: they come off the request and the slots reopen, with one notice; an emptied batch is cancelled', function (): void {
    $one = lnkUnit($this);
    $two = lnkUnit($this);
    $batch = $this->link->handle($this->sender, $this->request, [$one->getKey(), $two->getKey()])['batch'];
    $before = lnkNotices('INCOMING_UNIT_WITHDRAWN');

    app(ReleaseUnitsFromBatchAction::class)->handle($batch, [$one->getKey()], $this->sender, 'Needed here.');

    expect($one->fresh()->request_unit_id)->toBeNull()
        ->and($one->fresh()->batch_id)->toBeNull()
        ->and($this->wb1->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Open)
        ->and(lnkNotices('INCOMING_UNIT_WITHDRAWN'))->toBe($before + 1);

    app(ReleaseUnitsFromBatchAction::class)->handle($batch->fresh(), [$two->getKey()], $this->sender, 'Needed here too.');

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($batch->timeline()->pluck('action')->all())->toBe([BloodBatchAction::Created, BloodBatchAction::UnitsRemoved, BloodBatchAction::UnitsRemoved, BloodBatchAction::Cancelled]);
});

it('tells the sender once, not once per unit, when the requester turns several units of a request batch down (R4.2.10)', function (): void {
    $units = [lnkUnit($this), lnkUnit($this), lnkUnit($this, component: 'PACKED_RBC')];
    $batch = $this->link->handle($this->sender, $this->request, array_map(fn (BloodUnit $unit): string => (string) $unit->getKey(), $units))['batch'];
    $before = lnkNotices('INCOMING_UNIT_REJECTED');

    app(RejectBatchUnitsAction::class)->handle($batch, null, 'We found stock.', $this->peerAdmin);

    expect(lnkNotices('INCOMING_UNIT_REJECTED'))->toBe($before + 1);
});

it('takes the units off the request when the requester turns them down before pickup, and cancels an emptied batch', function (): void {
    $one = lnkUnit($this);
    $batch = $this->link->handle($this->sender, $this->request, [$one->getKey()])['batch'];

    app(RejectBatchUnitsAction::class)->handle($batch, null, 'We found stock.', $this->peerAdmin);

    expect($one->fresh()->request_unit_id)->toBeNull()
        ->and($one->fresh()->batch_id)->toBeNull()
        ->and($this->wb1->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled);
});

it('does not move the units of a request batch to another batch: they are released and linked again', function (): void {
    $one = lnkUnit($this);
    $batch = $this->link->handle($this->sender, $this->request, [$one->getKey()])['batch'];

    expect(fn () => app(MoveUnitsToBatchAction::class)->handle($batch, [$one->getKey()], null, $this->sender))
        ->toThrow(ValidationException::class, 'released and linked again');

    expect($one->fresh()->batch_id)->toBe($batch->getKey());
});

it('takes a unit out of its batch when it comes off the request another way, and ends the batch when none is left', function (): void {
    $one = lnkUnit($this);
    $batch = $this->link->handle($this->sender, $this->request, [$one->getKey()])['batch'];

    // The holder's own Release from request, on the unit.
    app(ReleaseLinkedUnitAction::class)->handle($one->fresh(), 'Changed our mind.', $this->sender);

    expect($one->fresh()->batch_id)->toBeNull()
        ->and($one->fresh()->request_unit_id)->toBeNull()
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled);
});
