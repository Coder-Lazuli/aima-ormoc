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

const VISIT_API_DEVICE = '3c8d2e51-7a46-4b19-9d03-5e1f6a2b7c80';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

/** @return array{0: User, 1: Donor, 2: array<string, string>} */
function visitApiDonor(): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);

    app(DeviceTrustService::class)->trust($user, VISIT_API_DEVICE, 'ANDROID', 'Visit test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => VISIT_API_DEVICE])->save();

    return [$user, $donor, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => VISIT_API_DEVICE]];
}

function visitApiAttempt(Donor $donor, DonationAttemptStatus $status, ?string $startedAt, ?string $endedAt = null): DonationAttempt
{
    return DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => $status,
        'started_at' => $startedAt,
        'ended_at' => $endedAt,
    ]);
}

function visitApiEntry(DonationAttempt $attempt, DonationAction $action, string $at): void
{
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => $action,
        'recorded_by' => $attempt->created_by,
        'occured_at' => $at,
    ]);
}

it('gives the visit in progress with the step the donor waits for and what to expect, as the donor panel does (R4.3)', function (): void {
    [, $donor, $headers] = visitApiDonor();
    $visit = visitApiAttempt($donor, DonationAttemptStatus::WaitingInterview, '2026-11-05 09:00:00');
    visitApiEntry($visit, DonationAction::Applied, '2026-11-05 09:00:00');

    $this->withHeaders($headers)->getJson('/api/v1/donor/visit')
        ->assertOk()
        ->assertJsonPath('id', (string) $visit->id)
        ->assertJsonPath('status', 'WAITING_INTERVIEW')
        ->assertJsonPath('waiting_for', 'interview')
        ->assertJsonPath('instruction', 'Staff will ask about your health and donation history. Stay nearby for your call.')
        ->assertJsonCount(1, 'stages');
});

it('says there is no visit in progress with 204, for a donor whose visits are all finished (R4.3)', function (): void {
    [, $donor, $headers] = visitApiDonor();
    visitApiAttempt($donor, DonationAttemptStatus::Donated, '2026-10-01 09:00:00', '2026-10-01 10:00:00');

    $this->withHeaders($headers)->getJson('/api/v1/donor/visit')->assertNoContent();
});

it("never shows another donor's visit in progress (R4.3, R7.x)", function (): void {
    [, $donor, $headers] = visitApiDonor();
    [, $someoneElse] = visitApiDonor();
    visitApiAttempt($someoneElse, DonationAttemptStatus::WaitingPhlebotomy, '2026-11-05 09:00:00');

    $this->withHeaders($headers)->getJson('/api/v1/donor/visit')->assertNoContent();
});

it("leaves a facility's screening reveal out of the visit's steps (R4.3, B76)", function (): void {
    [, $donor, $headers] = visitApiDonor();
    $visit = visitApiAttempt($donor, DonationAttemptStatus::WaitingInitialScreening, '2026-11-05 09:00:00');
    visitApiEntry($visit, DonationAction::Applied, '2026-11-05 09:00:00');
    visitApiEntry($visit, DonationAction::ScreeningRevealed, '2026-11-05 09:30:00');

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/visit')->assertOk();

    expect($response->json('stages'))->toHaveCount(1)
        ->and(json_encode($response->json()))->not->toContain('Screening result revealed');
});

it('holds the visit until the Terms are accepted (R1.15)', function (): void {
    [$user, , $headers] = visitApiDonor();
    $user->forceFill(['termsconditions_consented' => false])->save();

    $this->withHeaders($headers)->getJson('/api/v1/donor/visit')->assertForbidden();
    $this->withHeaders($headers)->getJson('/api/v1/donor/history/years')->assertForbidden();
});

it("offers the years of the donor's own finished visits, newest first, and not a visit still open (R4.3)", function (): void {
    [, $donor, $headers] = visitApiDonor();
    [, $someoneElse] = visitApiDonor();
    visitApiAttempt($donor, DonationAttemptStatus::Donated, '2024-03-01 09:00:00', '2024-03-01 10:00:00');
    visitApiAttempt($donor, DonationAttemptStatus::Deferred, '2026-02-01 09:00:00', '2026-02-01 10:00:00');
    visitApiAttempt($donor, DonationAttemptStatus::Donated, '2026-06-01 09:00:00', '2026-06-01 10:00:00');
    visitApiAttempt($donor, DonationAttemptStatus::WaitingInterview, '2027-01-01 09:00:00');
    visitApiAttempt($someoneElse, DonationAttemptStatus::Donated, '2019-01-01 09:00:00', '2019-01-01 10:00:00');

    $this->withHeaders($headers)->getJson('/api/v1/donor/history/years')
        ->assertOk()
        ->assertExactJson(['years' => [2026, 2024]]);
});

it('filters the history by year, and ignores a year the donor has no visits in, as the web does (R4.3)', function (): void {
    [, $donor, $headers] = visitApiDonor();
    visitApiAttempt($donor, DonationAttemptStatus::Donated, '2024-03-01 09:00:00', '2024-03-01 10:00:00');
    visitApiAttempt($donor, DonationAttemptStatus::Donated, '2026-06-01 09:00:00', '2026-06-01 10:00:00');

    $this->withHeaders($headers)->getJson('/api/v1/donor/history?year=2024')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->withHeaders($headers)->getJson('/api/v1/donor/history?year=2010')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});
