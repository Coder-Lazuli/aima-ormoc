<?php

use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\Batches\Pages\CreateBatch;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\Notification;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, B149 — the Create batch page: where the units go, the scans one after another with a quick answer for each, and
| Submit, which checks every unit again and sets the passing ones aside in a new batch (or in the one the page was opened from).
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'STAFF');
    $this->peer = T::facility('Receiving Blood Bank');
    T::staff(T::user(T::profile('Receiver', 'Blood')), $this->peer, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

function heldUnit(object $test, array $overrides = [], BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, $overrides);
}

it('answers each scan at once: the unit and whether it is still in screening, or why it cannot join (R4.2.10)', function (): void {
    $ok = heldUnit($this);
    $screening = heldUnit($this, status: BloodUnitStatus::Quarantined);
    $processing = heldUnit($this, status: BloodUnitStatus::Processing);
    $expired = heldUnit($this, ['expiration' => now()->subDay()]);
    $labelled = heldUnit($this, ['external_din' => 'W1234 26 000001', 'external_product_code' => 'E0001V00']);
    $theirs = T::unit($this->peer, T::staff(T::user(T::profile('Other', 'Clerk')), $this->peer, 'ADMINISTRATOR'), BloodUnitStatus::Stored);

    $page = Livewire::test(CreateBatch::class);

    $answer = fn (string $mode, ?string $serial, ?string $din = null, ?string $product = null, array $scanned = []): array => $page->instance()->checkScan($mode, $serial, $din, $product, $scanned);

    expect($answer('serial', $ok->getKey()))->toMatchArray(['ok' => true, 'unit' => ['serial' => $ok->getKey(), 'short' => ShortCode::of($ok->getKey()), 'type' => 'O+', 'component' => 'Whole blood', 'expires' => $ok->expiration->format('M j, Y g:i A'), 'waiting' => false, 'external' => '', 'din' => '', 'product' => '', 'url' => BloodUnitResource::getUrl('view', ['record' => $ok->getKey()])]])
        ->and($answer('serial', $screening->getKey())['unit']['waiting'])->toBeTrue()
        ->and($answer('label', null, 'W1234 26 000001', 'E0001V00')['unit']['serial'])->toBe($labelled->getKey())
        ->and($answer('serial', $processing->getKey()))->toBe(['ok' => false, 'reason' => 'Still being processed: its components are not made yet.'])
        ->and($answer('serial', $expired->getKey()))->toBe(['ok' => false, 'reason' => 'Past its expiration.'])
        ->and($answer('serial', $ok->getKey(), scanned: [$ok->getKey()]))->toBe(['ok' => false, 'reason' => 'Already scanned.'])
        // Another facility's unit, a DIN without its product code and a number that does not exist read the same.
        ->and($answer('serial', $theirs->getKey()))->toBe(['ok' => false, 'reason' => 'No unit with that number is held by this facility.'])
        ->and($answer('label', null, 'W1234 26 000001', null))->toBe(['ok' => false, 'reason' => 'No unit with that number is held by this facility.'])
        ->and($answer('serial', 'no-such-unit'))->toBe(['ok' => false, 'reason' => 'No unit with that number is held by this facility.']);
});

it('sets the scanned units aside in a new batch and tells the facility once (R4.2.10)', function (): void {
    $one = heldUnit($this);
    $two = heldUnit($this, status: BloodUnitStatus::Quarantined);

    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'batch' => 'new', 'units' => [$one->getKey(), $two->getKey()], 'notes' => 'For Monday.'])
        ->call('submit')
        ->assertNotified()
        ->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => BloodBatch::query()->sole()]));

    $batch = BloodBatch::query()->sole();

    expect($batch->status)->toBe(BloodBatchStatus::Open)
        ->and($batch->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and($batch->units()->count())->toBe(2)
        ->and($one->fresh()->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and($batch->stateLabel())->toBe('Waiting for screening')
        ->and(Notification::query()->count())->toBe(1);
});

it('makes a new batch every time, even for a facility that already has an open one (R4.2.10)', function (): void {
    $first = heldUnit($this);
    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'units' => [$first->getKey()]])
        ->call('submit');

    $open = BloodBatch::query()->sole();

    // The same facility again: a second batch, not the open one.
    $second = heldUnit($this);
    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'units' => [$second->getKey()]])
        ->call('submit');

    expect(BloodBatch::query()->count())->toBe(2)
        ->and($open->fresh()->units()->count())->toBe(1);

    // A batch that exists is changed with Manage units, on its own page (ManageBatchUnitsTest).
    Livewire::withQueryParams(['batch' => $open->getKey()])->test(CreateBatch::class)->assertSet('data.kind', 'facility')->assertSet('data.units', []);
});

it('says why when nothing could be set aside, and reserves nothing', function (): void {
    $expired = heldUnit($this, ['expiration' => now()->subDay()]);

    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'batch' => 'new', 'units' => [$expired->getKey()]])
        ->call('submit')
        ->assertNotified('Nothing was reserved')
        ->assertNoRedirect();

    expect(BloodBatch::query()->count())->toBe(0)
        ->and($expired->fresh()->batch_id)->toBeNull();
});

it('goes through with the units that pass and names the others', function (): void {
    $ok = heldUnit($this);
    $expired = heldUnit($this, ['expiration' => now()->subDay()]);

    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'batch' => 'new', 'units' => [$ok->getKey(), $expired->getKey()]])
        ->call('submit')
        ->assertNotified('Some units were not set aside')
        ->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => BloodBatch::query()->sole()]));

    expect($ok->fresh()->batch_id)->not->toBeNull()
        ->and($expired->fresh()->batch_id)->toBeNull();
});

it('refuses this facility, and a facility that cannot be set aside for, on the destination step', function (): void {
    $unit = heldUnit($this);

    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->bank->bsf_id, 'batch' => 'new', 'units' => [$unit->getKey()]])
        ->call('submit')
        ->assertHasFormErrors(['destination_bsf_id']);

    expect($unit->fresh()->batch_id)->toBeNull();
});

it('shows a new batch, what it is for and the units on the Review step (R4.2.10)', function (): void {
    $unit = heldUnit($this);

    // Another facility's stock: the facility's name.
    Livewire::test(CreateBatch::class)
        ->fillForm(['destination_bsf_id' => $this->peer->bsf_id, 'units' => [$unit->getKey()]])
        ->assertSee('New Batch')
        ->assertSee($this->peer->full_name)
        ->assertSee(ShortCode::of($unit->getKey()));

    // A paper request: the patient and the blood type it will be made for, before any request exists.
    Livewire::test(CreateBatch::class)
        ->fillForm(['kind' => 'paper', 'paper_blood_group' => 'O+', 'patient_name' => 'Maria Santos', 'physician' => 'Dr. Reyes', 'units' => [$unit->getKey()]])
        ->assertSee('New paper request')
        ->assertSee('Maria Santos');

});
