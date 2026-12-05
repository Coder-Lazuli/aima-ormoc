<?php

use App\Enums\DonationAttemptStatus;
use App\Models\BloodDrive;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\BloodDrives\DonorDriveRead;
use App\Services\BloodRequests\DonorRequestRead;
use App\Services\Device\DeviceTrustService;
use App\Support\Help\DonorHelpContent;
use Database\Seeders\AuditActionTypeSeeder;
use Tests\Support\BloodUnitFixtures as T;

/*
| What the donor panel's Eligibility page says around the state (B122), through the API: the "You can help" callout
| (matching requests and upcoming drives), the visit-underway callout, whether to offer the donation locations, and the
| "About eligibility" help. The counts come from the readers the page uses and the sentences from `EligibilityGuidance`,
| so the app shows what the web shows.
*/

const GUIDANCE_API_DEVICE = '9d2f6b48-1c7e-4a35-8e90-3b5a7c1d0f62';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();
});

/**
 * @param  ?int  $donatedDaysAgo  A finished donation that many days ago; none for a first-time donor.
 * @return array{0: User, 1: Donor, 2: array<string, string>}
 */
function guidanceApiDonor(?int $donatedDaysAgo = 100): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE']);

    if ($donatedDaysAgo !== null) {
        DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated,
            'started_at' => now()->subDays($donatedDaysAgo),
            'ended_at' => now()->subDays($donatedDaysAgo),
        ]);
    }

    app(DeviceTrustService::class)->trust($user, GUIDANCE_API_DEVICE, 'ANDROID', 'Guidance test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => GUIDANCE_API_DEVICE])->save();

    return [$user->fresh(), $donor, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => GUIDANCE_API_DEVICE]];
}

/** A published O+ request with a slot still waiting, which the donor's blood can give toward. */
function guidanceApiRequest(): void
{
    static $sequence = 0;
    $sequence++;
    $facility = T::facility("Guidance Bank {$sequence}");
    $staff = T::staff(T::user(T::profile('Guide', "Staff{$sequence}")), $facility, 'ADMINISTRATOR');
    $request = T::request($facility, $staff, bloodType: 'O', rhFactor: 'POSITIVE', published: true);
    T::requestUnit($request, 'WHOLE_BLOOD', 'PENDING');
}

it('offers an eligible donor what they can help with, counted by the readers the web uses (B122)', function (): void {
    [$user, , $headers] = guidanceApiDonor(100);
    guidanceApiRequest();
    guidanceApiRequest();
    BloodDrive::factory()->create();

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')->assertOk();

    expect($response->json('suggestions.requests'))->toBe(app(DonorRequestRead::class)->suggestionCountFor($user))->toBe(2)
        ->and($response->json('suggestions.drives'))->toBe(app(DonorDriveRead::class)->forDonor($user, 1, page: 1)->total())->toBe(1)
        ->and($response->json('suggestions.title'))->toBe('You can help')
        ->and($response->json('suggestions.message'))->toBe('2 matching blood requests need donors. 1 blood drive is upcoming or ongoing.');
});

it('has no suggestions when there is nothing to offer, the donor cannot donate yet, or a visit is underway (B122)', function (int $donatedDaysAgo, bool $request, bool $visit): void {
    [, $donor, $headers] = guidanceApiDonor($donatedDaysAgo);
    if ($request) {
        guidanceApiRequest();
    }
    if ($visit) {
        DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::WaitingInterview,
            'started_at' => now(),
            'ended_at' => null,
        ]);
    }

    $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')->assertOk()->assertJsonPath('suggestions', null);
})->with([
    'nothing to offer' => [100, false, false],
    'inside the interval, with a request' => [10, true, false],
    'a visit underway, with a request' => [100, true, true],
]);

it('tells a donor with a visit underway where to continue it, in the web\'s words (B122)', function (): void {
    [, $donor, $headers] = guidanceApiDonor(100);
    $facility = T::facility('Visit Bank');
    DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $facility->getKey(),
        'status' => DonationAttemptStatus::WaitingInterview,
        'started_at' => now(),
        'ended_at' => null,
    ]);

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')->assertOk();

    expect($response->json('visit.title'))->toBe('You have a donation visit underway')
        ->and($response->json('visit.site_name'))->toBe($facility->getFilamentName())
        ->and($response->json('visit.message'))->toBe('Continue your visit at '.$facility->getFilamentName().'. Staff will guide you through the next step.')
        ->and($response->json('show_donation_locations'))->toBeFalse();
});

it('has no visit callout when there is none (B122)', function (): void {
    [, , $headers] = guidanceApiDonor(100);

    $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')->assertOk()->assertJsonPath('visit', null);
});

it('offers the donation locations to a donor who is not eligible yet, and not to an eligible one (B122)', function (?int $donatedDaysAgo, bool $expected): void {
    [, , $headers] = guidanceApiDonor($donatedDaysAgo);

    $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')->assertOk()
        ->assertJsonPath('show_donation_locations', $expected);
})->with([
    'a first-time donor' => [null, true],
    'inside the interval' => [10, true],
    'past the interval' => [100, false],
]);

it('tells a donor past the oldest age that they can no longer donate, and offers them nothing to do about it (R4.1)', function (): void {
    [$user, , $headers] = guidanceApiDonor(100);
    $user->profile->forceFill(['birthdate' => now()->subYears(70)->toDateString()])->save();
    guidanceApiRequest();
    BloodDrive::factory()->create();

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')->assertOk();

    expect($response->json('status'))->toBe('age_limit')
        ->and($response->json('summary'))->toContain('Over the donation age limit')
        ->and($response->json('eligible_date'))->toBeNull()
        // Nothing to suggest, and nowhere to go to donate.
        ->and($response->json('suggestions'))->toBeNull()
        ->and($response->json('show_donation_locations'))->toBeFalse();

    $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertOk()
        ->assertJsonPath('user.eligibility_status', 'age_limit')
        ->assertJsonPath('user.next_donation', $response->json('summary'));
});

it('carries the About eligibility help the donor panel shows, from the one shared content (B122)', function (): void {
    [, , $headers] = guidanceApiDonor(100);

    $help = $this->withHeaders($headers)->getJson('/api/v1/donor/eligibility')->assertOk()->json('help');

    expect($help)->toHaveCount(3)
        ->and(array_column($help, 'title'))->toBe(['How your return date is worked out', 'Understanding a deferral', 'Before you visit'])
        ->and($help)->toBe(app(DonorHelpContent::class)->eligibilityHelp());
});
