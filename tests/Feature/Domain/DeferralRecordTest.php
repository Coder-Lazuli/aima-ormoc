<?php

use App\Enums\BsfStatus;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\Facilities\FacilityInFlight;
use App\Support\DonorAvailability;
use Illuminate\Support\Facades\DB;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.4, R4.4, B75: the bank that recorded a deferral reads its severity. Every other bank reads only that the donor is
| deferred (and until when, for a temporary one), never the severity, the facility, the time or the reason. The donor's
| own app names the facility (R4.3).
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->recording = T::facility('Recording Bank');
    $this->recordingStaff = T::staff(T::user(T::profile('Recording', 'Admin')), $this->recording, 'ADMINISTRATOR');
    $this->other = T::facility('Other Bank');
});

function deferredBy(object $test, DeferralSeverity $severity, ?DateTimeInterface $until = null, string $note = 'Private clinical note.'): Donor
{
    $donor = T::donor(T::profile('Deferred'.fake()->unique()->numberBetween(1, 99999)));

    $attempt = DonationAttempt::factory()->create([
        'blood_bank_id' => $test->recording->getKey(),
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Deferred,
        'ended_at' => now(),
        'outcome_notes' => $note,
        'created_by' => $test->recordingStaff->getKey(),
        'updated_by' => $test->recordingStaff->getKey(),
    ]);

    $donor->applyDeferral($severity, $attempt->getKey(), now(), $until);

    return $donor->fresh();
}

it('shows a deferral\'s severity and end only to the bank that recorded it, and Deferred to every other (R4.2.4, B75)', function (DeferralSeverity $severity, bool $dated): void {
    $donor = deferredBy($this, $severity, $dated ? now()->addDays(30) : null);
    $until = $dated ? 'Until '.$donor->deferred_until->toFormattedDateString() : null;

    $recorder = DonorAvailability::of($donor, $this->recording->getKey(), false, false, null);
    $other = DonorAvailability::of($donor, $this->other->getKey(), false, false, null);

    expect($recorder->state)->toBe($severity)
        ->and($recorder->note)->toBe($until)
        ->and($other->state)->toBe(DonorAvailability::DEFERRED)
        ->and($other->note)->toBe($until);
})->with([
    'temporary' => [DeferralSeverity::Temporary, true],
    'indefinite' => [DeferralSeverity::Indefinite, false],
    'permanent' => [DeferralSeverity::Permanent, false],
]);

it('reads a deferral whose recording bank is not known as another bank\'s (R4.4, B75)', function (): void {
    $donor = T::donor(T::profile('Unsourced'));
    $donor->update(['deferral_status' => DeferralSeverity::Permanent, 'deferred_until' => null]);

    expect(DonorAvailability::of($donor->fresh(), $this->recording->getKey(), false, false, null)->state)->toBe(DonorAvailability::DEFERRED);
});

it('names an attempt in progress only to the bank holding it, and reads Not available to every other (R4.4, B75)', function (): void {
    $donor = T::donor(T::profile('Busy'));

    $here = DonorAvailability::of($donor, $this->recording->getKey(), true, true, null);
    $elsewhere = DonorAvailability::of($donor, $this->other->getKey(), true, false, null);

    expect($here->state)->toBe(DonorAvailability::CURRENTLY_DONATING)
        ->and($elsewhere->state)->toBe(DonorAvailability::NOT_AVAILABLE)
        ->and($elsewhere->note)->toBeNull();
});

it('says a deferral has lapsed only to the bank that recorded it (R4.4, B75)', function (): void {
    $donor = deferredBy($this, DeferralSeverity::Temporary, now()->addDay());
    $donor->update(['deferred_until' => now()->subDay()->toDateString()]);
    $donor = $donor->fresh();

    expect(DonorAvailability::of($donor, $this->recording->getKey(), false, false, null)->note)->toStartWith('Deferral lapsed ')
        ->and(DonorAvailability::of($donor, $this->other->getKey(), false, false, null)->note)->toBeNull();
});

it('names the facility that recorded a deferral in force for the donor\'s own app, marks a decommissioned one, and names none once it has lapsed (R4.3)', function (): void {
    $lasting = deferredBy($this, DeferralSeverity::Indefinite);

    expect($lasting->deferralFacility())->toBe(['name' => 'Recording Bank', 'decommissioned' => false]);

    DB::table('bsf_verified')->where('id', $this->recording->getKey())->update(['status' => BsfStatus::Decommissioned->value]);

    expect($lasting->fresh()->deferralFacility()['decommissioned'])->toBeTrue();

    $lapsed = deferredBy($this, DeferralSeverity::Temporary, now()->subDay());
    $lapsed->update(['deferred_until' => now()->subDay()->toDateString()]);

    expect($lapsed->fresh()->deferralFacility())->toBeNull();
});

it('counts the donors a facility deferred for good, so decommissioning can say they stay deferred (R4.2.4)', function (): void {
    deferredBy($this, DeferralSeverity::Indefinite);
    deferredBy($this, DeferralSeverity::Permanent);
    deferredBy($this, DeferralSeverity::Temporary, now()->addDays(30));

    expect(app(FacilityInFlight::class)->lastingDeferrals($this->recording))->toBe(2)
        ->and(app(FacilityInFlight::class)->lastingDeferrals(T::facility('Third Bank')))->toBe(0);
});
