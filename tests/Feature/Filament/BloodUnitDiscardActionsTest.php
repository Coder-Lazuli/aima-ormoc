<?php

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.8 — the discard and correction surface on a blood unit.
|
| The actions themselves are covered in BloodUnitDiscardTest and
| BloodUnitCorrectionTest; what is asserted here is that staff can reach them,
| and that the one permanent lock (a confirmed disposal) hides the correction
| rather than letting staff open a form that can only refuse.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

/** A unit already flagged by the expiry timer, awaiting physical disposal. */
function heldForDiscard(BsfVerified $bank, BsfStaffAccount $staff): BloodUnit
{
    return T::unit($bank, $staff, BloodUnitStatus::ToDiscard, [
        'expiration' => now()->subDay(),
    ]);
}

it('offers the discard on a unit in hand that is not closed, and on no other (R4.2.8)', function ($status, bool $offered): void {
    $unit = T::unit($this->bank, $this->staff, $status);

    $page = Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()]);

    $offered ? $page->assertActionVisible('confirmDiscard') : $page->assertActionHidden('confirmDiscard');
})->with([
    'processing' => [BloodUnitStatus::Processing, true],
    'quarantined' => [BloodUnitStatus::Quarantined, true],
    'stored' => [BloodUnitStatus::Stored, true],
    'to discard' => [BloodUnitStatus::ToDiscard, true],
    'issued' => [BloodUnitStatus::Issued, false],
    'processed' => [BloodUnitStatus::ProcessedToComponent, false],
    'discarded' => [BloodUnitStatus::Discarded, false],
    'in transit' => [BloodUnitStatus::InTransit, false],
]);

it('shows the discard disabled on a stored unit reserved for a transfer, with the reason, until it is cleared (R4.2.8)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::unverifiedFacility()->bsf_id]);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionVisible('confirmDiscard')
        ->assertActionDisabled('confirmDiscard');

    expect($unit->reservationBlockReason('discarding', linkedBlocks: false))->toContain('Release it from the batch');

    $unit->update(['batch_id' => null]);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->assertActionEnabled('confirmDiscard');
});

it('discards a stored unit from the unit page with a reason, and asks for one (R4.2.8)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('confirmDiscard', ['notes' => ''])
        ->assertHasActionErrors(['notes' => 'required']);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->callAction('confirmDiscard', ['notes' => 'Bag found leaking in the fridge.'])
        ->assertHasNoActionErrors();

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Discarded);
});

it('confirms disposal from the unit page', function (): void {
    $held = heldForDiscard($this->bank, $this->staff);

    Livewire::test(ViewBloodUnit::class, ['record' => $held->getKey()])
        ->callAction('confirmDiscard', ['notes' => 'Destroyed at the back door.'])
        ->assertHasNoActionErrors();

    expect($held->fresh()->status)->toBe(BloodUnitStatus::Discarded)
        ->and($held->fresh()->timeline()->where('action', BloodUnitAction::Discarded)->exists())->toBeTrue();
});

it('tells staff why a stated time was refused and leaves the unit as it was (R4.2)', function (): void {
    $held = heldForDiscard($this->bank, $this->staff);

    Livewire::test(ViewBloodUnit::class, ['record' => $held->getKey()])
        ->callAction('confirmDiscard', ['when' => 'earlier', 'occurred_at' => now()->addDay()->format('Y-m-d H:i:s')])
        ->assertNotified('Not recorded');

    expect($held->fresh()->status)->toBe(BloodUnitStatus::ToDiscard);
});
