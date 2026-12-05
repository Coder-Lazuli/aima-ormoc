<?php

use App\Enums\DeferralSeverity;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodRequest;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Support\DonorStanding;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Tests\Support\BloodUnitFixtures as T;

/*
| The one definition of "eligible" (DonorStanding), by date.
|
| Three terms keep a donor out and each is a date: the last completed donation plus the
| interval (90 days), a temporary deferral's `deferred_until`, and turning 66 (R4.1, 65 is
| included). Neither of the first two is the longer by rule - a deferral can be as short as
| one day - so the cases below put each one alone in front, and the time of day is shown to
| play no part.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 3, 9, 0, 0));

    T::seedReferenceData();

    $this->bank = T::facility('Standing Bank');
    $this->staff = T::staff(T::user(T::profile('Standing', 'Staff')), $this->bank);
});

/**
 * A donor, optionally with a completed donation `donatedDaysAgo` days back (at the given
 * time of day) and a deferral on the row.
 */
function standingDonor(
    ?int $donatedDaysAgo = null,
    string $donatedAt = '10:00',
    ?DeferralSeverity $deferral = null,
    ?string $until = null,
    ?string $birthdate = null,
): Donor {
    $donor = T::donor(T::profile('Standing'.uniqid()));

    if ($birthdate !== null) {
        $donor->profile->update(['birthdate' => $birthdate]);
        $donor = $donor->fresh();
    }

    if ($donatedDaysAgo !== null) {
        [$hour, $minute] = array_map('intval', explode(':', $donatedAt));
        $ended = now()->subDays($donatedDaysAgo)->setTime($hour, $minute);
        $staff = test()->staff;

        DonationAttempt::query()->create([
            'donor_id' => $donor->getKey(),
            'blood_bank_id' => test()->bank->getKey(),
            'status' => DonationAttemptStatus::Donated->value,
            'started_at' => $ended->copy()->subHour(),
            'ended_at' => $ended,
            'created_by' => $staff->getKey(),
            'updated_by' => $staff->getKey(),
            'version' => 1,
        ]);
    }

    if ($deferral !== null) {
        $donor->update(['deferral_status' => $deferral, 'deferred_until' => $until]);
    }

    return $donor->refresh();
}

it('is eligible, with nothing to wait out, when the donor has never donated or been deferred', function (): void {
    $standing = standingDonor()->standing();

    expect($standing->isEligibleOn(now()))->toBeTrue()
        ->and($standing->earliestEligibleOn())->toBeNull()
        ->and($standing->blockedBy(now()))->toBeNull();
});

it('keeps a donor out for 90 days after a donation, counted in dates', function (): void {
    $standing = standingDonor(donatedDaysAgo: 89)->standing();

    expect($standing->isEligibleOn(now()))->toBeFalse()
        ->and($standing->isEligibleOn(now()->addDay()))->toBeTrue()
        ->and($standing->earliestEligibleOn()->toDateString())->toBe(now()->addDay()->toDateString())
        ->and($standing->blockedBy(now()))->toBe('interval');
});

it('ignores the time of day: a donation late on the 90th day back is already clear this morning', function (): void {
    // Donated 90 days ago at 23:30; now is 09:00. By the clock that is 89 days and 9 hours,
    // by the date it is the 90th day.
    expect(standingDonor(donatedDaysAgo: 90, donatedAt: '23:30')->standing()->isEligibleOn(now()))->toBeTrue()
        ->and(standingDonor(donatedDaysAgo: 89, donatedAt: '00:05')->standing()->isEligibleOn(now()))->toBeFalse();
});

it('is eligible from the first instant of the clearing day', function (): void {
    $standing = standingDonor(donatedDaysAgo: 89)->standing();

    expect($standing->isEligibleOn(now()->addDay()->startOfDay()))->toBeTrue()
        ->and($standing->isEligibleOn(now()->startOfDay()->subSecond()->addDay()))->toBeFalse();
});

it('keeps a donor out for a one-day temporary deferral and no longer', function (): void {
    $standing = standingDonor(deferral: DeferralSeverity::Temporary, until: now()->addDay()->toDateString())->standing();

    expect($standing->isEligibleOn(now()))->toBeFalse()
        ->and($standing->blockedBy(now()))->toBe('deferral')
        ->and($standing->isEligibleOn(now()->addDay()))->toBeTrue()
        ->and($standing->earliestEligibleOn()->toDateString())->toBe(now()->addDay()->toDateString());
});

it('waits for the interval when it is the later of the two (a short deferral, a recent donation)', function (): void {
    $standing = standingDonor(
        donatedDaysAgo: 10,
        deferral: DeferralSeverity::Temporary,
        until: now()->addDays(5)->toDateString(),
    )->standing();

    expect($standing->blockedBy(now()))->toBe('interval')
        ->and($standing->earliestEligibleOn()->toDateString())->toBe(now()->subDays(10)->addDays(90)->toDateString())
        // Past the deferral, still inside the interval.
        ->and($standing->isEligibleOn(now()->addDays(6)))->toBeFalse();
});

it('waits for the deferral when it is the later of the two (an old donation, a long deferral)', function (): void {
    $standing = standingDonor(
        donatedDaysAgo: 100,
        deferral: DeferralSeverity::Temporary,
        until: now()->addDays(20)->toDateString(),
    )->standing();

    expect($standing->blockedBy(now()))->toBe('deferral')
        ->and($standing->earliestEligibleOn()->toDateString())->toBe(now()->addDays(20)->toDateString())
        ->and($standing->isEligibleOn(now()->addDays(19)))->toBeFalse()
        ->and($standing->isEligibleOn(now()->addDays(20)))->toBeTrue();
});

it('lets an expired temporary deferral stop blocking on its own', function (): void {
    $standing = standingDonor(deferral: DeferralSeverity::Temporary, until: now()->subDay()->toDateString())->standing();

    expect($standing->isEligibleOn(now()))->toBeTrue();
});

it('is never eligible under an indefinite or permanent deferral, whatever the date', function (): void {
    foreach ([DeferralSeverity::Indefinite, DeferralSeverity::Permanent] as $severity) {
        $standing = standingDonor(donatedDaysAgo: 400, deferral: $severity)->standing();

        expect($standing->isDeferredForGood())->toBeTrue()
            ->and($standing->isEligibleOn(now()->addYears(5)))->toBeFalse()
            ->and($standing->earliestEligibleOn())->toBeNull()
            ->and($standing->blockedBy(now()))->toBe('deferral');
    }
});

it('cannot hold a temporary deferral without a date, or a date without one', function (): void {
    $donor = standingDonor();

    expect(fn () => $donor->forceFill(['deferral_status' => DeferralSeverity::Temporary, 'deferred_until' => null])->save())
        ->toThrow(QueryException::class);

    $donor->refresh();

    expect(fn () => $donor->forceFill(['deferral_status' => DeferralSeverity::Indefinite, 'deferred_until' => now()->addDay()->toDateString()])->save())
        ->toThrow(QueryException::class);

    $donor->refresh();

    expect(fn () => $donor->forceFill(['deferral_status' => null, 'deferred_until' => now()->addDay()->toDateString()])->save())
        ->toThrow(QueryException::class);
});

it('refuses a dateless temporary deferral outright, rather than guess where it places the donor', function (): void {
    expect(fn () => new DonorStanding(null, null, DeferralSeverity::Temporary, null))
        ->toThrow(LogicException::class);
});

it('is not eligible on a date before the last donation (a start cannot precede it)', function (): void {
    $standing = standingDonor(donatedDaysAgo: 5)->standing();

    expect($standing->isEligibleOn(now()->subDays(10)))->toBeFalse();
});

it('reads the standing of one definition through eligibility() and the deferral check', function (): void {
    $donor = standingDonor(donatedDaysAgo: 30, deferral: DeferralSeverity::Temporary, until: now()->addDays(3)->toDateString());
    $eligibility = $donor->eligibility();

    expect($eligibility['eligible'])->toBeFalse()
        ->and($eligibility['deferred'])->toBeTrue()
        ->and($eligibility['can_donate_again_on']->toDateString())->toBe(now()->subDays(30)->addDays(90)->toDateString())
        ->and($eligibility['earliest_eligible_on']->toDateString())->toBe(now()->subDays(30)->addDays(90)->toDateString())
        ->and($donor->isDeferred(now()->addDays(3)))->toBeFalse()
        ->and($donor->isDeferred(now()->addDays(2)))->toBeTrue();
});

it('keeps an attempt in progress out of the standing, since it is about today and not about a date', function (): void {
    $donor = standingDonor();
    DonationAttempt::query()->create([
        'donor_id' => $donor->getKey(),
        'blood_bank_id' => $this->bank->getKey(),
        'status' => DonationAttemptStatus::WaitingInterview->value,
        'started_at' => now(),
        'created_by' => $this->staff->getKey(),
        'updated_by' => $this->staff->getKey(),
        'version' => 1,
    ]);

    expect($donor->standing()->isEligibleOn(now()))->toBeTrue()
        ->and($donor->eligibility()['eligible'])->toBeFalse()
        ->and($donor->eligibility()['open_attempt'])->not->toBeNull();
});

it('builds from plain dates for a caller that has no donor row', function (): void {
    $standing = new DonorStanding(
        CarbonImmutable::parse('2026-01-01'),
        CarbonImmutable::parse('2026-03-26'),
        null,
        null,
    );

    expect($standing->isEligibleOn(CarbonImmutable::parse('2026-03-25 23:59')))->toBeFalse()
        ->and($standing->isEligibleOn(CarbonImmutable::parse('2026-03-26 00:00')))->toBeTrue();
});

/*
| Parity: the one definition and every query built from it agree, donor by donor and day by
| day. A scope that drifts from DonorStanding fails here by naming the donor and the day.
*/
it('is held to by every scope: the helper, the donation search, a drive and a request all agree', function (): void {
    $cases = [
        'never donated' => [],
        'donated 30 days ago' => ['donatedDaysAgo' => 30],
        'donated 89 days ago' => ['donatedDaysAgo' => 89],
        'donated 90 days ago, late' => ['donatedDaysAgo' => 90, 'donatedAt' => '23:30'],
        'donated 91 days ago' => ['donatedDaysAgo' => 91],
        'deferral lapsed' => ['deferral' => DeferralSeverity::Temporary, 'until' => '-1'],
        'deferral ends today' => ['deferral' => DeferralSeverity::Temporary, 'until' => '0'],
        'one-day deferral' => ['deferral' => DeferralSeverity::Temporary, 'until' => '1'],
        'long deferral' => ['deferral' => DeferralSeverity::Temporary, 'until' => '30'],
        'recent donation, short deferral' => ['donatedDaysAgo' => 10, 'deferral' => DeferralSeverity::Temporary, 'until' => '5'],
        'old donation, long deferral' => ['donatedDaysAgo' => 100, 'deferral' => DeferralSeverity::Temporary, 'until' => '20'],
        'indefinite' => ['donatedDaysAgo' => 200, 'deferral' => DeferralSeverity::Indefinite],
        'permanent' => ['deferral' => DeferralSeverity::Permanent],
        // R4.1: 65 is included, so a donor is eligible until the day before the 66th birthday, whatever else holds.
        'turns 66 in 6 days' => ['birthdate' => now()->subYearsNoOverflow(66)->addDays(6)->toDateString()],
        'turned 66 today' => ['birthdate' => now()->subYearsNoOverflow(66)->toDateString()],
        'turned 66 a year ago' => ['birthdate' => now()->subYearsNoOverflow(67)->toDateString()],
        'turns 66 in 6 days, donated 30 days ago' => ['donatedDaysAgo' => 30, 'birthdate' => now()->subYearsNoOverflow(66)->addDays(6)->toDateString()],
    ];

    $donors = [];

    foreach ($cases as $label => $case) {
        $until = isset($case['until']) ? now()->addDays((int) $case['until'])->toDateString() : null;

        $donor = standingDonor(
            $case['donatedDaysAgo'] ?? null,
            $case['donatedAt'] ?? '10:00',
            $case['deferral'] ?? null,
            $until,
            $case['birthdate'] ?? null,
        );

        DonorAccount::factory()->create(['user_id' => T::user($donor->profile)->id]);

        $donors[$label] = $donor;
    }

    $request = new BloodRequest(['blood_type' => 'O', 'rh_factor' => 'POSITIVE']);

    foreach ([0, 1, 2, 5, 6, 20, 21, 30, 31, 60, 75, 89, 90, 91, 120] as $offset) {
        $day = now()->addDays($offset);

        $inScope = [
            'eligibleOn' => Donor::query()->eligibleOn($day)->pluck('id')->all(),
            'currentlyEligible' => Donor::query()->currentlyEligible($day)->pluck('id')->all(),
            'eligibleByDriveDate' => Donor::query()->eligibleByDriveDate($day->copy()->setTime(8, 0))->pluck('id')->all(),
            // Before 17:00 the day itself; from 17:00 the next day.
            'matchable' => Donor::query()->matchableForPublishedRequest($request, $day->copy()->setTime(9, 0))->pluck('id')->all(),
            'matchable after 17:00' => Donor::query()->matchableForPublishedRequest($request, $day->copy()->subDay()->setTime(17, 30))->pluck('id')->all(),
        ];

        foreach ($donors as $label => $donor) {
            $expected = $donor->standing()->isEligibleOn($day);

            foreach ($inScope as $scope => $ids) {
                expect(in_array($donor->getKey(), $ids, true))
                    ->toBe($expected, "{$scope} disagrees with the standing for '{$label}' on day +{$offset}");
            }
        }
    }
});

it('is eligible through the day before the 66th birthday and not from it (R4.1)', function (): void {
    $donor = standingDonor(birthdate: now()->subYearsNoOverflow(66)->addDay()->toDateString());

    expect($donor->standing()->isEligibleOn(now()))->toBeTrue()
        ->and($donor->standing()->isEligibleOn(now()->addDay()))->toBeFalse()
        ->and($donor->standing()->blockedBy(now()->addDay()))->toBe('age')
        ->and($donor->eligibility()['too_old'])->toBeFalse()
        ->and($donor->eligibility(now()->addDay())['too_old'])->toBeTrue();
});

it('has no day to wait for once the donor is past the oldest age by then, and none if they already are (R4.1)', function (): void {
    $turnsSoon = standingDonor(donatedDaysAgo: 30, birthdate: now()->subYearsNoOverflow(66)->addDays(10)->toDateString());
    $already = standingDonor(birthdate: now()->subYearsNoOverflow(70)->toDateString());
    $later = standingDonor(donatedDaysAgo: 30, birthdate: now()->subYearsNoOverflow(66)->addDays(100)->toDateString());

    // Eligible again in 54 days: 10 days to the birthday is too few, 100 is enough.
    expect($turnsSoon->standing()->earliestEligibleOn())->toBeNull()
        ->and($already->standing()->earliestEligibleOn())->toBeNull()
        ->and($later->standing()->earliestEligibleOn()?->toDateString())->toBe(now()->subDays(30)->addDays(90)->toDateString());
});

it('names the same day as the earliest one that the scopes accept', function (): void {
    foreach ([['donatedDaysAgo' => 30], ['deferral' => DeferralSeverity::Temporary, 'until' => 12], ['donatedDaysAgo' => 5, 'deferral' => DeferralSeverity::Temporary, 'until' => 3]] as $case) {
        $donor = standingDonor(
            $case['donatedDaysAgo'] ?? null,
            '10:00',
            $case['deferral'] ?? null,
            isset($case['until']) ? now()->addDays($case['until'])->toDateString() : null,
        );

        $earliest = $donor->standing()->earliestEligibleOn();

        expect($earliest)->not->toBeNull()
            ->and(Donor::query()->eligibleOn($earliest)->whereKey($donor->getKey())->exists())->toBeTrue()
            ->and(Donor::query()->eligibleOn($earliest->subDay())->whereKey($donor->getKey())->exists())->toBeFalse();
    }
});
