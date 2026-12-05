<?php

use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonorAccountStatus;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use Illuminate\Support\Carbon;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3-TAC14 - eligible by the drive's date.
|
| This is the one eligibility derivation in the system that projects FORWARD:
| it asks about a date that has not arrived yet. That is why it cannot reuse
| scopeCurrentlyEligible(), and the difference is not academic - a donor whose
| 90-day mark falls two days before the drive is eligible for it while not being
| eligible today.
|
| The formula under test is R6.3's, pointed at the drive's start:
|
|     effective_eligible_date =
|       CASE WHEN deferral_status = 'TEMPORARY'
|            THEN GREATEST(last_donated_at + 90 days, deferred_until)
|            ELSE last_donated_at + 90 days
|       END
|
| and the cases below are the ones that can each fail alone.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 3, 9, 0, 0));

    T::seedReferenceData();

    // The drive's own date. Far enough out that "aged out by then" and "not
    // aged out" are genuinely different questions.
    $this->driveStart = Carbon::create(2026, 11, 20, 8, 0, 0);
});

/**
 * A donor account, plus the donor behind it. Returned as a pair because every
 * query in this file starts from `donors` while every exclusion is expressed
 * through the account.
 */
function donorWithAccount(string $lastName = 'Doe'): array
{
    $profile = T::profile($lastName);
    $donor = T::donor($profile);
    // The account hangs off a user, and the user off the same profile - which
    // is the shape T::donor() leaves behind, since it mints no user of its own.
    $user = T::user($profile);

    return [$donor, DonorAccount::factory()->create(['user_id' => $user->id])];
}

/** A completed donation, `daysAgo` days back. R6.3 dates this by `occured_at`. */
function completedDonation(Donor $donor, int $daysAgo, BsfVerified $bank): void
{
    $staff = T::staff(T::user(T::profile('Staff', 'Record')), $bank);

    $attempt = DonationAttempt::query()->create([
        'donor_id' => $donor->getKey(),
        'blood_bank_id' => $bank->getKey(),
        'status' => 'DONATED',
        'started_at' => now()->subDays($daysAgo + 1),
        'ended_at' => now()->subDays($daysAgo),
        'created_by' => $staff->getKey(),
        'updated_by' => $staff->getKey(),
        'version' => 1,
    ]);

    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->getKey(),
        'action' => DonationAction::Donated,
        'description' => 'Donated.',
        'recorded_by' => $staff->getKey(),
        'occured_at' => now()->subDays($daysAgo),
        'created_at' => now()->subDays($daysAgo),
    ]);
}

/** The donors this drive considers eligible. */
function eligibleFor(Carbon $driveStart): array
{
    return Donor::query()
        ->eligibleByDriveDate($driveStart)
        ->pluck('id')
        ->all();
}

it('includes a donor who has never donated, since there is no interval to wait out', function (): void {
    [$donor] = donorWithAccount('FirstTimer');

    expect(eligibleFor($this->driveStart))->toContain($donor->getKey());
});

it('includes a donor whose 90-day mark falls before the drive but not today', function (): void {
    // The forward projection, and the reason this scope exists. 45 days ago puts
    // the mark at 45 days after today - so not eligible *now*, but eligible by
    // a drive 48 days out.
    $bank = T::facility('Blood Bank');
    [$donor] = donorWithAccount('AlmostReady');

    completedDonation($donor, daysAgo: 45, bank: $bank);

    expect(Donor::query()->currentlyEligible()->pluck('id')->all())->not->toContain($donor->getKey())
        ->and(eligibleFor($this->driveStart))->toContain($donor->getKey());
});

it('excludes a donor whose 90-day mark falls after the drive', function (): void {
    $bank = T::facility('Blood Bank');
    [$donor] = donorWithAccount('TooSoon');

    completedDonation($donor, daysAgo: 10, bank: $bank);

    expect(eligibleFor($this->driveStart))->not->toContain($donor->getKey());
});

it('excludes an indefinitely or permanently deferred donor regardless of the interval', function (): void {
    $bank = T::facility('Blood Bank');

    foreach ([DeferralSeverity::Indefinite, DeferralSeverity::Permanent] as $severity) {
        [$donor, $account] = donorWithAccount($severity->value);

        // Old enough that the interval is not the problem.
        completedDonation($donor, daysAgo: 200, bank: $bank);
        $donor->update([
            'deferral_status' => $severity,
            'deferred_until' => null,
        ]);

        expect(eligibleFor($this->driveStart))->not->toContain($donor->getKey());
    }
});

it('excludes a temporary-deferred donor whose deferral outlasts the drive', function (): void {
    // R5.3-TAC14's GREATEST(): the eligible date is the LATER of the interval
    // mark and `deferred_until`. Here the interval passed 200 days ago, so the
    // interval is not the constraint - but the deferral runs past the drive's
    // own date, and that later date is the one that counts.
    $bank = T::facility('Blood Bank');
    [$donor] = donorWithAccount('DeferralOutlasts');

    completedDonation($donor, daysAgo: 200, bank: $bank);
    $donor->update([
        'deferral_status' => DeferralSeverity::Temporary,
        'deferred_until' => $this->driveStart->copy()->addDays(3)->toDateString(),
    ]);

    expect(eligibleFor($this->driveStart))->not->toContain($donor->getKey());
});

it('includes a temporary-deferred donor whose deferral expires before the drive', function (): void {
    // The other half of the same GREATEST(): here the deferral is the earlier
    // date, so the interval decides and the donor is eligible.
    $bank = T::facility('Blood Bank');
    [$donor] = donorWithAccount('DeferralClears');

    completedDonation($donor, daysAgo: 200, bank: $bank);
    $donor->update([
        'deferral_status' => DeferralSeverity::Temporary,
        'deferred_until' => $this->driveStart->copy()->subDays(30)->toDateString(),
    ]);

    expect(eligibleFor($this->driveStart))->toContain($donor->getKey());
});

it('excludes a deactivated or suspended account however old the donation is', function (): void {
    // R2.1 and R5.3-EX16 agree: the account's own state is the gate, not the
    // donation history. The deferral of every other exclusion means this has to
    // be asserted with a donor who is otherwise perfectly eligible.
    $bank = T::facility('Blood Bank');

    foreach ([DonorAccountStatus::Deactivated, DonorAccountStatus::Suspended] as $status) {
        [$donor, $account] = donorWithAccount($status->value);

        completedDonation($donor, daysAgo: 200, bank: $bank);
        $account->update(['active_status' => $status]);

        expect(eligibleFor($this->driveStart))->not->toContain($donor->getKey());
    }
});

it('dates the interval from the donation event, not from the attempt row', function (): void {
    // R6.3 defines `last_donated_at` as the `occured_at` of the most recent
    // DONATED entry, so a late-entered donation ages from when it happened.
    //
    // The boundary is measured against the DRIVE's date, not today. The drive
    // starts 48 days out, so a donation 50 days back has aged out by then (its mark is
    // 40 days from today), and one 40 days back has not (its mark is 50 days from today). Both dates sit either
    // side, so this fails if the projection is pointed at now() instead - which
    // would put the mark in the past and exclude both.
    $bank = T::facility('Blood Bank');

    [$agedOut] = donorWithAccount('AgedOut');
    completedDonation($agedOut, daysAgo: 50, bank: $bank);

    [$notAgedOut] = donorWithAccount('NotAgedOut');
    completedDonation($notAgedOut, daysAgo: 40, bank: $bank);

    $eligible = eligibleFor($this->driveStart);

    expect($eligible)->toContain($agedOut->getKey())
        ->and($eligible)->not->toContain($notAgedOut->getKey());
});

it('excludes a never-donated donor whose temporary deferral still runs on the drive date (R5.3-TAC14)', function (): void {
    [$deferred] = donorWithAccount('StillDeferred');
    $deferred->update(['deferral_status' => 'TEMPORARY', 'deferred_until' => $this->driveStart->copy()->addDays(5)->toDateString()]);

    [$lapsed] = donorWithAccount('LapsedByThen');
    $lapsed->update(['deferral_status' => 'TEMPORARY', 'deferred_until' => $this->driveStart->copy()->subDays(5)->toDateString()]);

    $ids = eligibleFor($this->driveStart);

    expect($ids)->not->toContain($deferred->getKey())
        ->and($ids)->toContain($lapsed->getKey());
});
