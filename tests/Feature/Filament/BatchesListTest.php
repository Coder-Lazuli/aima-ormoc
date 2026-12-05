<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\ReturnBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\InboundBatches\Pages\ListInboundBatches;
use App\Filament\Facility\Resources\OutboundBatches\Pages\ListOutboundBatches;
use App\Models\BloodBatch;
use App\Models\BsfStaffAccount;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, B164: Outbound batches lists the batches a facility sends and Inbound batches the batches coming to it, each its own
| sidebar item. Each opens on what is still open or in transit; Closed and All hold the rest. A facility sees a batch only as its
| sender or its receiver (R7.4).
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Our Blood Bank');
    $this->user = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->user, $this->bank, 'STAFF');
    $this->peer = T::facility('Their Blood Bank');
    $this->peerStaff = T::staff(T::user(T::profile('Peer', 'Clerk')), $this->peer, 'STAFF');
    $this->third = T::facility('Third Blood Bank');
    $this->thirdStaff = T::staff(T::user(T::profile('Third', 'Clerk')), $this->third, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);
});

function listedBatch(object $from, object $to, BloodBatchStatus $status = BloodBatchStatus::Open, ?string $requestId = null): BloodBatch
{
    $by = BsfStaffAccount::query()->where('bsf_verified_id', $from->getKey())->firstOrFail();

    return BloodBatch::query()->create([
        'id' => (string) Str::uuid(), 'from_verified_bsf_id' => $from->getKey(), 'target_kind' => $requestId === null ? 'FACILITY' : 'REQUEST',
        'destination_bsf_id' => $to->bsf_id, 'request_id' => $requestId, 'status' => $status->value,
        'created_by' => $by->getKey(), 'updated_by' => $by->getKey(),
    ]);
}

it('lists only the batches this facility sends on Outbound batches, by what is still being made, in transit or done (R4.2.10)', function (): void {
    $open = listedBatch($this->bank, $this->peer);
    $moving = listedBatch($this->bank, $this->peer, BloodBatchStatus::InTransit);
    $closed = listedBatch($this->bank, $this->peer, BloodBatchStatus::Closed);
    $cancelled = listedBatch($this->bank, $this->peer, BloodBatchStatus::Cancelled);
    $coming = listedBatch($this->peer, $this->bank);

    Livewire::test(ListOutboundBatches::class)
        ->assertSet('activeTab', 'open')
        ->assertCanSeeTableRecords([$open])
        ->assertCanNotSeeTableRecords([$moving, $closed, $cancelled, $coming]);

    Livewire::test(ListOutboundBatches::class)->set('activeTab', 'in-transit')
        ->assertCanSeeTableRecords([$moving])
        ->assertCanNotSeeTableRecords([$open, $closed, $coming]);

    Livewire::test(ListOutboundBatches::class)->set('activeTab', 'closed')
        ->assertCanSeeTableRecords([$closed, $cancelled])
        ->assertCanNotSeeTableRecords([$open, $moving, $coming]);

    Livewire::test(ListOutboundBatches::class)->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$open, $moving, $closed, $cancelled])
        ->assertCanNotSeeTableRecords([$coming]);
});

it('lists only the batches coming to this facility on Inbound batches, still to receive or done (R4.2.10)', function (): void {
    $waiting = listedBatch($this->peer, $this->bank);
    $moving = listedBatch($this->peer, $this->bank, BloodBatchStatus::InTransit);
    $closed = listedBatch($this->peer, $this->bank, BloodBatchStatus::Closed);
    $cancelled = listedBatch($this->peer, $this->bank, BloodBatchStatus::Cancelled);
    $sent = listedBatch($this->bank, $this->peer);

    Livewire::test(ListInboundBatches::class)
        ->assertSet('activeTab', 'coming')
        ->assertCanSeeTableRecords([$waiting, $moving])
        ->assertCanNotSeeTableRecords([$closed, $cancelled, $sent]);

    Livewire::test(ListInboundBatches::class)->set('activeTab', 'closed')
        ->assertCanSeeTableRecords([$closed, $cancelled])
        ->assertCanNotSeeTableRecords([$waiting, $moving, $sent]);

    Livewire::test(ListInboundBatches::class)->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$waiting, $moving, $closed, $cancelled])
        ->assertCanNotSeeTableRecords([$sent]);
});

it('never lists a batch between two other facilities, on any tab of either list or in a search (R7.4)', function (): void {
    $mine = listedBatch($this->bank, $this->peer);
    $between = listedBatch($this->peer, $this->third);
    $betweenClosed = listedBatch($this->third, $this->peer, BloodBatchStatus::Closed);

    foreach ([ListOutboundBatches::class => ['open', 'in-transit', 'closed', 'all'], ListInboundBatches::class => ['coming', 'closed', 'all']] as $page => $tabs) {
        foreach ($tabs as $tab) {
            Livewire::test($page)->set('activeTab', $tab)->assertCanNotSeeTableRecords([$between, $betweenClosed]);
        }
    }

    // A search by facility name finds only the batch this facility is part of.
    Livewire::test(ListOutboundBatches::class)
        ->set('activeTab', 'all')
        ->searchTable('Third')
        ->assertCanNotSeeTableRecords([$mine, $between, $betweenClosed])
        ->searchTable('Their')
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$between, $betweenClosed]);
});

it('reads a ready batch as Ready to its sender and as Ready for pickup to its receiver, and shows the request (R4.2.10)', function (): void {
    $out = listedBatch($this->bank, $this->peer);
    $in = listedBatch($this->peer, $this->bank);
    $request = T::request($this->peer, $this->peerStaff, 'O', 'POSITIVE', published: true);
    $forRequest = listedBatch($this->bank, $this->peer, requestId: $request->getKey());

    Livewire::test(ListOutboundBatches::class)
        ->assertTableColumnStateSet('state', 'Ready', $out)
        ->assertTableColumnStateSet('request', null, $out)
        ->assertTableColumnStateSet('request', ShortCode::of($request->getKey()), $forRequest);

    Livewire::test(ListInboundBatches::class)->assertTableColumnStateSet('state', 'Ready for pickup', $in);
});

it('groups by facility, request or status on each list without losing or showing another facility\'s batch (R4.2.10, R7.4)', function (): void {
    $request = T::request($this->peer, $this->peerStaff, 'O', 'POSITIVE', published: true);
    $mine = listedBatch($this->bank, $this->peer, requestId: $request->getKey());
    $theirs = listedBatch($this->peer, $this->bank);
    $between = listedBatch($this->peer, $this->third);

    foreach (['facility', 'request_id', 'state'] as $group) {
        Livewire::test(ListOutboundBatches::class)->set('activeTab', 'all')->set('tableGrouping', $group)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs, $between]);

        Livewire::test(ListInboundBatches::class)->set('activeTab', 'all')->set('tableGrouping', $group)
            ->assertCanSeeTableRecords([$theirs])
            ->assertCanNotSeeTableRecords([$mine, $between]);
    }
});

it('counts a batch\'s units for its sender as everything handed over, for its receiver as the units still to come and those it took in (R4.2.10)', function (): void {
    $send = fn () => T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $taken = $send();
    $left = $send();
    $batch = app(DispatchBatchAction::class)->handle(app(AddUnitsToBatchAction::class)->handle($this->staff, $this->peer->bsf_id, [(string) $taken->getKey(), (string) $left->getKey()])['batch'], $this->staff);

    Livewire::test(ListOutboundBatches::class)->set('activeTab', 'in-transit')->assertTableColumnStateSet('units_count', 2, $batch);

    // The receiver takes one in: it is out of the batch, and still counted.
    app(ReceiveTransferredUnitAction::class)->handle($taken->fresh(), $this->peer, $this->peerStaff);

    Livewire::test(ListOutboundBatches::class)->set('activeTab', 'in-transit')->assertTableColumnStateSet('units_count', 2, $batch->fresh());

    // The receiver sees the same count.
    $this->actingAs($this->peerStaff->user, 'facility');
    Filament::setTenant($this->peer);

    Livewire::test(ListInboundBatches::class)->set('activeTab', 'coming')->assertTableColumnStateSet('units_count', 2, $batch->fresh());

    // The sender takes the rest back: the receiver counts only what it took in, the sender everything it handed over.
    app(ReturnBatchAction::class)->handle($batch->fresh(), $this->staff);

    Livewire::test(ListInboundBatches::class)->set('activeTab', 'all')->assertTableColumnStateSet('units_count', 1, $batch->fresh());

    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);

    Livewire::test(ListOutboundBatches::class)->set('activeTab', 'all')->assertTableColumnStateSet('units_count', 2, $batch->fresh());
});
