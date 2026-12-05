<?php

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use App\Services\Donors\DonorSelfServiceRead;
use Database\Seeders\AuditActionTypeSeeder;

/*
| The donor's donation record through the API (B121): the first and last donation and what comes next, read from the
| same place as the donor panel's Home and Overview (`DonorSelfServiceRead::stats`), so the app shows the figures the
| web shows and none of its own.
*/

const RECORD_API_DEVICE = '5e8a1c93-4b27-4d60-9f3e-2a7d6c0b8e15';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

/**
 * @param  list<int>  $donatedDaysAgo  One finished donation for each, in days.
 * @return array{0: User, 1: array<string, string>}
 */
function recordApiDonor(array $donatedDaysAgo = []): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);

    foreach ($donatedDaysAgo as $days) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated->value,
            'started_at' => now()->subDays($days),
            'ended_at' => now()->subDays($days),
        ]);
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Donated,
            'recorded_by' => $attempt->created_by,
            'occured_at' => now()->subDays($days),
        ]);
    }

    app(DeviceTrustService::class)->trust($user, RECORD_API_DEVICE, 'ANDROID', 'Record test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => RECORD_API_DEVICE])->save();

    return [$user->fresh(), ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => RECORD_API_DEVICE]];
}

it('gives the first and last donation as dates and the total, from the figures the donor panel shows (B121)', function (): void {
    [$user, $headers] = recordApiDonor([400, 200, 100]);

    $api = $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk()->json('user');
    $web = app(DonorSelfServiceRead::class)->stats($user);

    expect($api['total_donations'])->toBe(3)
        ->and($api['first_donation_on'])->toBe(now()->subDays(400)->toDateString())
        ->and($api['last_donation_on'])->toBe(now()->subDays(100)->toDateString())
        ->and($web['total_donated'])->toBe(3)
        // The web prints the same two days as "M j, Y"; the app formats the date itself.
        ->and(now()->subDays(400)->format('M j, Y'))->toBe($web['first_donated_at'])
        ->and(now()->subDays(100)->format('M j, Y'))->toBe($web['last_donated_at']);
});

it('has no dates for a donor with no donation yet (B121)', function (): void {
    [, $headers] = recordApiDonor();

    $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk()
        ->assertJsonPath('user.total_donations', 0)
        ->assertJsonPath('user.first_donation_on', null)
        ->assertJsonPath('user.last_donation_on', null);
});

it('says what comes next in the Overview\'s own words for each state (B121)', function (string $expected, array $donations): void {
    [$user, $headers] = recordApiDonor($donations);

    $next = $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk()->json('user.next_donation');

    expect($next)->toBe($expected)
        ->and(DonorSelfServiceRead::nextDonation(app(DonorSelfServiceRead::class)->stats($user)))->toBe($expected);
})->with([
    'a first-time donor' => ['Visit a blood bank', []],
    'past the interval' => ['Ready for screening', [100]],
]);

it('says when a donor inside the interval can return (B121)', function (): void {
    [$user, $headers] = recordApiDonor([10]);

    $next = $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk()->json('user.next_donation');

    expect($next)->toBe(app(DonorSelfServiceRead::class)->stats($user)['eligibility'])
        ->and($next)->toContain('Eligible from');
});
