<?php

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;

const HISTORY_API_DEVICE = '9b2f6a64-3c1d-4e7a-8f55-2d0c1e7a9b10';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

/** @return array{0: User, 1: Donor, 2: array<string, string>} */
function historyApiDonor(): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);

    app(DeviceTrustService::class)->trust($user, HISTORY_API_DEVICE, 'ANDROID', 'History test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => HISTORY_API_DEVICE])->save();

    return [$user, $donor, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => HISTORY_API_DEVICE]];
}

function historyApiVisit(Donor $donor, array $attributes = []): DonationAttempt
{
    return DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => '2026-10-01 09:00:00',
        'ended_at' => '2026-10-01 10:15:00',
        ...$attributes,
    ]);
}

function historyApiEntry(DonationAttempt $attempt, DonationAction $action, string $at): void
{
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => $action,
        'recorded_by' => $attempt->created_by,
        'occured_at' => $at,
    ]);
}

it("leaves a facility's screening reveal out of the donor's history (R4.3, B76)", function (): void {
    [, $donor, $headers] = historyApiDonor();
    $visit = historyApiVisit($donor);
    historyApiEntry($visit, DonationAction::Donated, '2026-10-01 10:15:00');
    historyApiEntry($visit, DonationAction::ScreeningRevealed, '2026-10-01 11:00:00');

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/history')->assertOk();

    expect(collect($response->json('data.0.stages'))->pluck('stage_name')->all())->toBe(['Donated'])
        ->and(json_encode($response->json()))->not->toContain('Screening result revealed');
});

it("lists only the donor's own finished visits, newest first (R4.3)", function (): void {
    [, $donor, $headers] = historyApiDonor();
    [, $someoneElse] = historyApiDonor();
    $older = historyApiVisit($donor, ['started_at' => '2026-08-01 09:00:00', 'ended_at' => '2026-08-01 10:00:00']);
    $newer = historyApiVisit($donor);
    historyApiVisit($donor, ['status' => DonationAttemptStatus::WaitingInterview, 'ended_at' => null]);
    historyApiVisit($someoneElse);

    $this->withHeaders($headers)->getJson('/api/v1/donor/history')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', (string) $newer->id)
        ->assertJsonPath('data.1.id', (string) $older->id);
});

it('filters the history by outcome and pages it ten at a time, as the web does (R4.3)', function (): void {
    [, $donor, $headers] = historyApiDonor();
    foreach (range(1, 11) as $day) {
        historyApiVisit($donor, ['started_at' => "2026-09-{$day} 09:00:00", 'ended_at' => "2026-09-{$day} 10:00:00"]);
    }
    historyApiVisit($donor, ['status' => DonationAttemptStatus::Deferred]);

    $this->withHeaders($headers)->getJson('/api/v1/donor/history?outcome=donated')
        ->assertOk()
        ->assertJsonCount(10, 'data')
        ->assertJsonPath('meta.total', 11)
        ->assertJsonPath('meta.last_page', 2);

    $this->withHeaders($headers)->getJson('/api/v1/donor/history?outcome=deferred')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('lists a finished visit that never recorded a blood type, with the blood group empty (R4.3)', function (): void {
    [, $donor, $headers] = historyApiDonor();
    historyApiVisit($donor, ['status' => DonationAttemptStatus::DonorCancelled, 'blood_type' => null, 'rh_factor' => null]);

    $this->withHeaders($headers)->getJson('/api/v1/donor/history')
        ->assertOk()
        ->assertJsonPath('data.0.blood_group', null);
});

it('holds the history until the Terms are accepted (R1.15)', function (): void {
    [$user, , $headers] = historyApiDonor();
    $user->forceFill(['termsconditions_consented' => false])->save();

    $this->withHeaders($headers)->getJson('/api/v1/donor/history')->assertForbidden();
});
