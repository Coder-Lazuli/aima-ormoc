<?php

use App\Enums\BloodUnitStatus;
use App\Enums\DonationAttemptStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Models\DonationAttempt;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R7.4, R2.2, R4.1 — only the blood bank that recorded a donation sees the donor of its unit and the
 * way to the attempt. A facility that holds the unit later sees neither, and nor does staff for a
 * blocked donor, whose attempts are closed to them.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->collector = T::facility('Collecting Blood Bank');
    $this->holder = T::facility('Holding Blood Bank');
    $this->collectorStaff = T::staff(T::user(T::profile('Collector', 'Clerk')), $this->collector, 'STAFF');
    $this->holderStaff = T::staff(T::user(T::profile('Holder', 'Clerk')), $this->holder, 'STAFF');

    $this->donor = T::donor(T::profile('DONORSURNAME', 'Dolores'));
    $this->unit = T::unit($this->collector, $this->collectorStaff, BloodUnitStatus::Stored, ['donor_id' => $this->donor->id]);
    DonationAttempt::factory()->create([
        'donor_id' => $this->donor->id,
        'blood_bank_id' => $this->collector->id,
        'status' => DonationAttemptStatus::Donated,
        'collected_blood_id' => $this->unit->serial_number,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('facility'));
});

function viewUnitAs($staff, $facility, $unit)
{
    test()->actingAs($staff->user, 'facility');
    Filament::setTenant($facility);

    return Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()]);
}

it('shows the donor and the attempt to the bank that recorded the donation (R7.4, R4.1)', function (): void {
    viewUnitAs($this->collectorStaff, $this->collector, $this->unit)
        ->assertSee('DONORSURNAME')
        ->assertSee('Open the donation attempt');
});

it('shows neither to a facility that holds the unit but did not record the donation (R7.4)', function (): void {
    $this->unit->update(['kept_by_verified_bsf' => $this->holder->getKey()]);

    viewUnitAs($this->holderStaff, $this->holder, $this->unit->fresh())
        ->assertDontSee('DONORSURNAME')
        ->assertDontSee('Open the donation attempt');
});

it('shows neither to staff while the donor is blocked (R2.2)', function (): void {
    $this->donor->profile->forceFill(['block_status' => ProfileBlockStatus::Blocked->value])->save();

    viewUnitAs($this->collectorStaff, $this->collector, $this->unit)
        ->assertDontSee('DONORSURNAME')
        ->assertDontSee('Open the donation attempt');
});
