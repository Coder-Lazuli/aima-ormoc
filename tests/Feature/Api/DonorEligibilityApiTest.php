<?php

use App\Enums\DeferralSeverity;
use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use App\Services\Donors\DonorSelfServiceRead;
use Database\Seeders\AuditActionTypeSeeder;

const ELIGIBILITY_API_DEVICE = 'c4e1a7b2-5d3f-4a90-8b61-7f2e9d0c3a48';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

/** @return array{0: User, 1: Donor, 2: array<string, string>} */
function eligibilityApiDonor(): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);

    app(DeviceTrustService::class)->trust($user, ELIGIBILITY_API_DEVICE, 'ANDROID', 'Eligibility test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => ELIGIBILITY_API_DEVICE])->save();

    return [$user, $donor, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => ELIGIBILITY_API_DEVICE]];
}

it("tells the app the donor's state in the web's own words, so it can show what the web shows (R6.3)", function (string $expected, ?int $donatedDaysAgo, bool $deferredForGood): void {
    [$user, $donor, $headers] = eligibilityApiDonor();

    if ($donatedDaysAgo !== null) {
        DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated,
            'started_at' => now()->subDays($donatedDaysAgo),
            'ended_at' => now()->subDays($donatedDaysAgo),
        ]);
    }
    if ($deferredForGood) {
        $donor->update(['deferral_status' => DeferralSeverity::Permanent]);
    }

    $response = $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk();

    // The donor panel's home reads the same value, so the two cannot say different things.
    expect($response->json('user.eligibility_status'))->toBe($expected)
        ->and(app(DonorSelfServiceRead::class)->profile($user)['eligibility_status'])->toBe($expected);
})->with([
    'a first-time donor' => ['first_donation', null, false],
    'inside the 90-day interval' => ['waiting', 10, false],
    'past the interval' => ['eligible', 100, false],
    'deferred for good' => ['deferred', 100, true],
]);

it('gives the details the web\'s Eligibility page shows: the state, the date it clears, and the deferral with its facility (R4.3, R6.3, B75)', function (): void {
    [$user, $donor, $headers] = eligibilityApiDonor();
    $deferral = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Deferred,
        'started_at' => now()->subDays(3),
        'ended_at' => now()->subDays(3),
    ]);
    $donor->update([
        'deferral_status' => DeferralSeverity::Temporary,
        'deferred_until' => now()->addDays(20)->toDateString(),
        'deferral_source_attempt_id' => $deferral->id,
    ]);

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')->assertOk();
    $web = app(DonorSelfServiceRead::class)->profile($user);

    expect($response->json('status'))->toBe($web['eligibility_status'])
        ->and($response->json('summary'))->toBe(DonorSelfServiceRead::eligibilitySummary($web))
        ->and($response->json('deferral'))->toBe($web['deferral'])
        ->and($response->json('deferral_status'))->toBe('TEMPORARY')
        ->and($response->json('deferral_facility'))->toBe($web['deferral_facility'])
        ->and($response->json('deferral_facility'))->not->toBeNull()
        ->and($response->json('deferred_until'))->toBe(now()->addDays(20)->toDateString())
        ->and($response->json('deferral_ended'))->toBeFalse();
});

it('says a temporary deferral has ended once its date has passed, as the web does (R4.2.4, R6.3)', function (): void {
    [, $donor, $headers] = eligibilityApiDonor();
    $donor->update([
        'deferral_status' => DeferralSeverity::Temporary,
        'deferred_until' => now()->subDay()->toDateString(),
    ]);

    $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')
        ->assertOk()
        ->assertJsonPath('deferral_ended', true);
});

it('shows a donor who never donated and was never deferred as having nothing to wait for (R6.3)', function (): void {
    [, , $headers] = eligibilityApiDonor();

    $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')
        ->assertOk()
        ->assertJsonPath('status', 'first_donation')
        ->assertJsonPath('eligible_date', null)
        ->assertJsonPath('deferral_status', null)
        ->assertJsonPath('days_since_donation', null);
});
