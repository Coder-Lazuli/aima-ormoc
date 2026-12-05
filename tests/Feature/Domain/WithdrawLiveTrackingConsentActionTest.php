<?php

use App\Actions\WithdrawLiveTrackingConsentAction;
use App\Models\Audit;
use App\Models\ConsentedDonorLiveBarangayLoc;
use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Profile;
use App\Models\User;
use Database\Factories\RegisteredLocation;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
});
function makeConsentingAccount(): array
{
    $profile = Profile::factory()->create(['first_name' => 'Donor', 'last_name' => 'User']);
    $user = User::factory()->create(['profile_id' => $profile->id, 'password' => bcrypt('password'), 'status' => 'VERIFIED']);
    Donor::factory()->create(['profile_id' => $profile->id]);

    $account = DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'active_status' => 'ACTIVE',
        'created_at' => now(),
    ]);

    $consent = ConsentedLivetrackingDonorAcc::create([
        'donor_acc_id' => $account->id,
        'consented_at' => now()->subDay(),
    ]);

    // A real barangay id, not a literal 1: these three tables ship empty, so a
    // hardcoded id pointed at a row that never existed and the FK rejected it.
    // One row only — consented_donor_live_barangay_locs_acc_unique allows a
    // single live location per consent, so the old second row was never legal.
    ConsentedDonorLiveBarangayLoc::create([
        'consented_donor_acc_id' => $consent->id,
        'live_barangay_id' => RegisteredLocation::barangayId(),
    ]);

    return [$user, $account, $consent];
}

it('hard-deletes the consent row and cascades the barangay locations', function (): void {
    [$user, $account] = makeConsentingAccount();

    app(WithdrawLiveTrackingConsentAction::class)->handle($account, $user);

    expect(ConsentedLivetrackingDonorAcc::count())->toBe(0)
        ->and(ConsentedDonorLiveBarangayLoc::count())->toBe(0);
});

it('audits LIVE_TRACKING_CONSENT_WITHDRAWN against the owning user', function (): void {
    [$user, $account, $consent] = makeConsentingAccount();

    app(WithdrawLiveTrackingConsentAction::class)->handle($account, $user);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'LIVE_TRACKING_CONSENT_WITHDRAWN'))
        ->firstOrFail();

    expect($audit->subject_type)->toBe('users')
        ->and($audit->subject_id)->toBe($user->id)
        ->and($audit->actor_id)->toBe($user->id)
        ->and($audit->details['donor_account_id'])->toBe($account->id)
        ->and($audit->details['consented_at'])->toBe($consent->consented_at->toISOString());
});

it('refuses to withdraw consent on another donor account', function (): void {
    [$owner, $account] = makeConsentingAccount();

    $other = User::factory()->create(['password' => bcrypt('password'), 'status' => 'VERIFIED']);

    expect(fn () => app(WithdrawLiveTrackingConsentAction::class)->handle($account, $other))
        ->toThrow(ValidationException::class, 'You can only withdraw live tracking consent on your own donor account.');

    expect(ConsentedLivetrackingDonorAcc::count())->toBe(1)
        ->and(Audit::query()->count())->toBe(0);
});

it('refuses to withdraw when no consent is active', function (): void {
    [$user] = makeConsentingAccount();
    $account = DonorAccount::where('user_id', $user->id)->firstOrFail();
    ConsentedLivetrackingDonorAcc::query()->delete();

    expect(fn () => app(WithdrawLiveTrackingConsentAction::class)->handle($account, $user))
        ->toThrow(ValidationException::class, 'Live location tracking consent is not currently active.');

    expect(Audit::query()->count())->toBe(0);
});
