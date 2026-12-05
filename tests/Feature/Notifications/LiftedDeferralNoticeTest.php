<?php

use App\Actions\LiftDeferralAction;
use App\Enums\BsfStaffRole;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\Support\BloodUnitFixtures as T;

/*
| R6.3, R4.2.4 - a deferral lifted by staff can make a donor eligible today, and waiting for the
| next 5 PM run to say so is the wrong delay for something staff just did. The lift sends the same
| eligibility notice the daily run would, once it commits, and the cycle ledger keeps the 5 PM run
| from sending it a second time.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    $this->travelTo(Carbon::parse('2026-03-25 10:00:00', 'Asia/Manila'));
});

/**
 * A donor with an active account, a completed donation $donatedDaysAgo days back, and an indefinite
 * deferral set by a later visit at this bank, plus an administrator of that bank to lift it.
 *
 * @return array{0: User, 1: Donor, 2: BsfStaffAccount}
 */
function deferredEligibleDonor(int $donatedDaysAgo, bool $withAccount = true): array
{
    $bank = T::facility('Ormoc Blood Bank');
    $admin = T::staff(T::user(T::profile('Admin')), $bank, BsfStaffRole::Administrator->value);

    $user = T::user(T::profile('Lifted', 'Donor'));
    $donor = T::donor($user->profile);

    if ($withAccount) {
        DonorAccount::factory()->create(['user_id' => $user->id]);
    }

    $donated = DonationAttempt::factory()->create([
        'donor_id' => $donor->id, 'blood_bank_id' => $bank->id, 'status' => DonationAttemptStatus::Donated,
        'started_at' => now()->subDays($donatedDaysAgo), 'ended_at' => now()->subDays($donatedDaysAgo),
    ]);
    DonationAttemptTimeline::create([
        'donation_attempt_id' => $donated->id, 'action' => DonationAction::Donated,
        'recorded_by' => $admin->id, 'occured_at' => now()->subDays($donatedDaysAgo),
    ]);

    $deferring = DonationAttempt::factory()->create([
        'donor_id' => $donor->id, 'blood_bank_id' => $bank->id, 'status' => DonationAttemptStatus::Deferred,
        'started_at' => now()->subDays(2), 'ended_at' => now()->subDays(2),
    ]);
    $deferring->timeline()->create([
        'action' => DonationAction::Deferred, 'details' => ['severity' => DeferralSeverity::Indefinite->value],
        'recorded_by' => $admin->id, 'occured_at' => now()->subDays(2),
    ]);
    $donor->update(['deferral_status' => DeferralSeverity::Indefinite, 'deferral_source_attempt_id' => $deferring->id, 'deferred_until' => null]);

    return [$user, $donor, $admin];
}

function eligibilityNotices(int $userId): int
{
    return Notification::query()
        ->whereHas('type', fn ($query) => $query->where('code', 'DONATION_ELIGIBLE'))
        ->whereHas('audience', fn ($query) => $query->where('user_id', $userId))
        ->count();
}

it('tells a donor at once that the lift made them eligible, and the 5 PM run does not tell them again (R6.3)', function (): void {
    [$user, $donor, $admin] = deferredEligibleDonor(donatedDaysAgo: 100);

    app(LiftDeferralAction::class)->handle($donor, ['reason' => 'Cleared on review.'], $admin);

    expect(eligibilityNotices($user->id))->toBe(1);

    $this->travelTo(Carbon::parse('2026-03-25 17:00:00', 'Asia/Manila'));
    $this->artisan('donors:remind-eligibility')->assertSuccessful();

    expect(eligibilityNotices($user->id))->toBe(1);
});

it('sends nothing at the lift to a donor who is not eligible yet, or has no account (R6.3)', function (int $donatedDaysAgo, bool $withAccount): void {
    [$user, $donor, $admin] = deferredEligibleDonor($donatedDaysAgo, $withAccount);

    app(LiftDeferralAction::class)->handle($donor, ['reason' => 'Cleared on review.'], $admin);

    expect(eligibilityNotices($user->id))->toBe(0)
        ->and($donor->refresh()->deferral_status)->toBeNull();
})->with([
    'donated 10 days ago, inside the interval' => [10, true],
    'eligible, but no donor account' => [100, false],
]);
