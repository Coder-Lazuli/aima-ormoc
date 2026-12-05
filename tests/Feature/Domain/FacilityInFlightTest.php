<?php

use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\DonationAttempt;
use App\Services\Facilities\FacilityInFlight;
use Tests\Support\BloodUnitFixtures as T;

/*
| R3.1: what a facility has in flight, as the Suspend and Decommission confirmations tell it. Each count has to
| separate what is open from what is over, and what the facility does from what others do toward it.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->facility = T::facility('Closing Bank');
    $this->staff = T::staff(T::user(T::profile('Closing', 'Staff')), $this->facility);
    $this->other = T::facility('Other Bank');
    $this->otherStaff = T::staff(T::user(T::profile('Other', 'Staff')), $this->other);
});

function attemptAt(object $bank, DonationAttemptStatus $status, array $overrides = []): DonationAttempt
{
    return DonationAttempt::factory()->create([
        'blood_bank_id' => $bank->getKey(),
        'donor_id' => T::donor(T::profile('Donor'.fake()->unique()->numberBetween(1, 9999)))->id,
        'status' => $status,
        ...$overrides,
    ]);
}

it('counts what a facility has in flight, and leaves what is over out (R3.1)', function (): void {
    $creator = $this->staff->getKey();

    // Attempts: one open here, one over, and one open at another bank for this facility's stock.
    attemptAt($this->facility, DonationAttemptStatus::WaitingInterview, ['created_by' => $creator, 'updated_by' => $creator]);
    attemptAt($this->facility, DonationAttemptStatus::Donated, ['created_by' => $creator, 'updated_by' => $creator]);
    attemptAt($this->other, DonationAttemptStatus::WaitingPhlebotomy, [
        'walkin_intended_bsf_id' => $this->facility->bsf_id,
        'created_by' => $this->otherStaff->getKey(),
        'updated_by' => $this->otherStaff->getKey(),
    ]);

    // Requests: one open, one cancelled.
    T::request($this->facility, $this->staff);
    T::request($this->facility, $this->staff)->update(['status' => BloodRequestStatus::Cancelled->value]);

    // Units it holds: stored (one reserved for another bank), quarantined, processing; an issued one is past all this.
    T::unit($this->facility, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => $this->other->bsf_id]);
    T::unit($this->facility, $this->staff, BloodUnitStatus::Quarantined);
    T::unit($this->facility, $this->staff, BloodUnitStatus::Processing);
    T::unit($this->facility, $this->staff, BloodUnitStatus::Issued);
    // On its way from it (custody is still its own), and on its way to it from another bank.
    T::unit($this->facility, $this->staff, BloodUnitStatus::InTransit, ['destination_bsf_id' => $this->other->bsf_id]);
    T::unit($this->other, $this->otherStaff, BloodUnitStatus::InTransit, ['destination_bsf_id' => $this->facility->bsf_id]);

    // Drives: one it hosts, a cancelled one it hosted, and another bank's drive it was invited to.
    BloodDrive::factory()->hostedBy($this->facility)->create(['created_by' => $this->staff->getKey()]);
    BloodDrive::factory()->hostedBy($this->facility)->create(['created_by' => $this->staff->getKey(), 'cancelled_at' => now()]);
    $theirs = BloodDrive::factory()->hostedBy($this->other)->create(['created_by' => $this->otherStaff->getKey()]);
    BloodDriveBsfPartner::query()->create(['blood_drive_id' => $theirs->getKey(), 'partner_bsf_id' => $this->facility->getKey(), 'invited_at' => now(), 'accepted_at' => null]);

    expect(app(FacilityInFlight::class)->counts($this->facility))->toBe([
        FacilityInFlight::ATTEMPTS => 1,
        FacilityInFlight::ATTEMPTS_FOR_IT => 1,
        FacilityInFlight::REQUESTS => 1,
        FacilityInFlight::UNITS_HELD => 3,
        FacilityInFlight::UNITS_RESERVED => 1,
        FacilityInFlight::UNITS_COMING => 1,
        FacilityInFlight::UNITS_GOING => 1,
        FacilityInFlight::DRIVES_HOSTED => 1,
        FacilityInFlight::DRIVES_PARTNER => 1,
    ]);
});

it('counts a unit still in screening that is set aside for another facility as reserved (R3.1, R4.2.10)', function (): void {
    T::unit($this->facility, $this->staff, BloodUnitStatus::Quarantined, ['destination_bsf_id' => $this->other->bsf_id]);
    T::unit($this->facility, $this->staff, BloodUnitStatus::Quarantined);

    $counts = app(FacilityInFlight::class)->counts($this->facility);

    expect($counts[FacilityInFlight::UNITS_HELD])->toBe(2)
        ->and($counts[FacilityInFlight::UNITS_RESERVED])->toBe(1);
});

it('says plainly when nothing is in flight (R3.1)', function (): void {
    expect(app(FacilityInFlight::class)->lines($this->facility))->toBe([])
        ->and(app(FacilityInFlight::class)->summary($this->facility))->toBe('Nothing is in flight for this facility.');
});
