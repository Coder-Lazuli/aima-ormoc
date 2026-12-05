<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodRequest;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.4's donor tier through the API: a signed-in donor opens a request they can give toward and gets what the donor
| panel's request page shows: the request, what their own situation means for it (a visit underway, or not eligible yet),
| and the blood banks they could give at, the requesting bank first and then the nearest to their home. The public
| reference lookup stays as it is, for the guest page.
*/

const REQUEST_API_DEVICE = '7c3d9a15-2e84-4b60-a1f7-9d5e0b3c6a28';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();
});

/** @return array{0: User, 1: array<string, string>} */
function requestApiDonor(string $type = 'O', string $rh = 'POSITIVE', ?int $lastDonatedDaysAgo = null): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id, 'blood_type' => $type, 'rh_factor' => $rh]);
    Contact::create([
        'contact' => fake()->unique()->safeEmail(),
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);

    if ($lastDonatedDaysAgo !== null) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated->value,
            'started_at' => now()->subDays($lastDonatedDaysAgo),
            'ended_at' => now()->subDays($lastDonatedDaysAgo),
        ]);
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Donated,
            'recorded_by' => $attempt->created_by,
            'occured_at' => now()->subDays($lastDonatedDaysAgo),
        ]);
    }

    app(DeviceTrustService::class)->trust($user, REQUEST_API_DEVICE, 'ANDROID', 'Request test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => REQUEST_API_DEVICE])->save();

    return [$user->fresh(), ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => REQUEST_API_DEVICE]];
}

/** @return array{0: BloodRequest, 1: BsfVerified} */
function requestApiRequest(string $type = 'O', string $rh = 'POSITIVE', string $facilityName = 'Requesting Bank', BsfKind $kind = BsfKind::BloodBank, string $component = 'WHOLE_BLOOD'): array
{
    static $sequence = 0;
    $sequence++;

    $facility = T::facility("{$facilityName} {$sequence}", $kind);
    $staff = T::staff(T::user(T::profile('Req', "Staff{$sequence}")), $facility, 'ADMINISTRATOR');
    $request = T::request($facility, $staff, bloodType: $type, rhFactor: $rh, published: true);
    T::requestUnit($request, $component, 'PENDING');

    return [$request, $facility];
}

function requestApiPlace(BsfVerified $facility, float $latitude, float $longitude): void
{
    $facility->forceFill(['latitude' => $latitude, 'longitude' => $longitude])->saveQuietly();
}

it('shows a donor a request for their exact blood type and Rh, and none for another type, compatible or not (R7.4)', function (): void {
    [, $headers] = requestApiDonor('O', 'NEGATIVE');
    [$same] = requestApiRequest('O', 'NEGATIVE');
    // The compatibility chart is gone (main, 2026-11-07): O- red cells could serve an A+ patient, but the request is not theirs.
    [$compatibleByTheOldChart] = requestApiRequest('A', 'POSITIVE', 'Other Bank', component: 'PACKED_RBC');

    $response = $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$same->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.reference', (string) $same->getKey())
        ->assertJsonPath('data.status_label', 'Pending');

    expect($response->json('data'))->not->toHaveKey('donor_match');

    $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$compatibleByTheOldChart->getKey()}")->assertNotFound();
});
it('carries the requesting facility\'s logo and initials, and neither once the facility is not available (R3.1, R7.4, B99)', function (): void {
    [, $headers] = requestApiDonor();
    [$request, $facility] = requestApiRequest();
    $facility->forceFill(['logo_img' => 'bsf/logos/requester.png'])->saveQuietly();

    $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")->assertOk()
        ->assertJsonPath('data.facility_logo_url', $facility->logoUrl)
        ->assertJsonPath('data.facility_initials', $facility->initials());

    // A suspended facility is withheld by name, so it is by mark too: the logo says who it is as the name does.
    $facility->forceFill(['status' => BsfStatus::Suspended])->saveQuietly();

    $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")->assertOk()
        ->assertJsonPath('data.facility_name', 'Requesting facility unavailable')
        ->assertJsonPath('data.facility_logo_url', null)
        ->assertJsonPath('data.facility_initials', null);
});

it('does not show a request the donor\'s blood cannot give toward, or one that is not published (R7.4)', function (): void {
    [, $headers] = requestApiDonor('A', 'POSITIVE');
    [$other] = requestApiRequest('B', 'NEGATIVE');
    [$unpublished, $facility] = requestApiRequest('A', 'POSITIVE');
    $unpublished->forceFill(['published_at' => null])->saveQuietly();

    $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$other->getKey()}")->assertNotFound();
    $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$unpublished->getKey()}")->assertNotFound();
    $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests/not-a-real-reference')->assertNotFound();
});

it('tells a donor with a visit underway to check it before planning another donation (R7.4)', function (): void {
    [$user, $headers] = requestApiDonor();
    [$request, $facility] = requestApiRequest();
    DonationAttempt::factory()->create([
        'donor_id' => $user->donor->id,
        'blood_bank_id' => $facility->getKey(),
        'status' => DonationAttemptStatus::WaitingInterview,
        'started_at' => now(),
        'ended_at' => null,
    ]);

    $response = $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")->assertOk();

    expect($response->json('data.guidance.state'))->toBe('visit')
        ->and($response->json('data.guidance.message'))->toContain('You have a donation visit underway')
        ->and($response->json('data.guidance.message'))->toContain($facility->getFilamentName());
});

it('tells a donor who cannot donate yet when to return, and that staff decide (R7.4)', function (): void {
    [, $headers] = requestApiDonor(lastDonatedDaysAgo: 10);
    [$request] = requestApiRequest();

    $response = $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")->assertOk();

    expect($response->json('data.guidance.state'))->toBe('profile')
        ->and($response->json('data.guidance.message'))->toContain('Return for screening from')
        ->and($response->json('data.guidance.message'))->toContain('Staff must assess your eligibility');
});

it('has no guidance for a donor who is ready (R7.4)', function (): void {
    [, $headers] = requestApiDonor();
    [$request] = requestApiRequest();

    $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.guidance.state', 'none')
        ->assertJsonPath('data.guidance.message', null);
});

it('lists the blood banks to give at, the requesting bank first and never a blood station (R3.1, R7.4)', function (): void {
    [$user, $headers] = requestApiDonor();
    [$request, $requester] = requestApiRequest(facilityName: 'Requester Bank');
    // No usable pin on the donor's home barangay, so no distance and the others are alphabetical.
    $user->profile->barangay->forceFill(['latitude' => 0, 'longitude' => 0])->saveQuietly();
    $zeta = T::facility('Zeta Bank');
    $alpha = T::facility('Alpha Bank');
    $station = T::facility('Some Station', BsfKind::BloodStation);

    $locations = $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")
        ->assertOk()->json('data.donation_locations');

    $names = collect($locations)->pluck('name')->all();

    // The donor has no home pin here, so the others are alphabetical, after the requester.
    expect($names[0])->toBe($requester->display_name)
        ->and(array_slice($names, 1))->toBe(['Alpha Bank', 'Zeta Bank'])
        ->and($names)->not->toContain('Some Station')
        ->and($locations[0]['is_requesting_facility'])->toBeTrue()
        ->and($locations[1]['is_requesting_facility'])->toBeFalse()
        ->and($locations[1]['distance_km'])->toBeNull();
});

it('orders the other blood banks nearest first from the donor\'s home barangay, with the distance (R3.4)', function (): void {
    [$user, $headers] = requestApiDonor();
    [$request, $requester] = requestApiRequest(facilityName: 'Requester Bank');
    $user->profile->barangay->forceFill(['latitude' => 11.0000, 'longitude' => 124.6000])->saveQuietly();
    $far = T::facility('Alpha Far Bank');
    $near = T::facility('Zeta Near Bank');
    requestApiPlace($far, 11.2000, 124.8000);
    requestApiPlace($near, 11.0100, 124.6100);
    requestApiPlace($requester, 11.5000, 125.0000);

    $locations = collect($this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")
        ->assertOk()->json('data.donation_locations'));

    expect($locations->pluck('name')->all())->toBe([$requester->display_name, 'Zeta Near Bank', 'Alpha Far Bank'])
        ->and($locations[1]['distance_km'])->toBeLessThan($locations[2]['distance_km'])
        ->and($locations[1]['distance_km'])->toBeGreaterThan(0);
});

it('carries the share link for an open request and none once it is closed (R5.5)', function (): void {
    [, $headers] = requestApiDonor();
    [$open] = requestApiRequest();
    [$closed] = requestApiRequest(facilityName: 'Closed Bank');
    $closed->forceFill(['status' => 'DONE'])->saveQuietly();

    $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$open->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.share_url', fn (string $url): bool => str_starts_with($url, 'https://www.facebook.com/sharer/sharer.php?u='));
    $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$closed->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.share_url', null);
});

it('never carries the patient, the physician, the slots or the handling facility (R7.4, R5.1)', function (): void {
    [, $headers] = requestApiDonor();
    [$request] = requestApiRequest();
    // A value, not a field name: a payload that renamed the column would still leak if the value rode along.
    $request->update(['physician' => 'DonorApiPhysicianSentinel']);

    $response = $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")->assertOk();

    expect(json_encode($response->json()))->not->toContain('Patient')->not->toContain('DonorApiPhysicianSentinel')
        ->and($response->json('data'))->not->toHaveKeys(['patient_name', 'physician', 'physician_personnel_id', 'units', 'request_units', 'from_verified_bsf_id']);
});

it('needs a sign-in and the accepted Terms (R1.15)', function (): void {
    [$user, $headers] = requestApiDonor();
    [$request] = requestApiRequest();

    $this->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")->assertUnauthorized();

    $user->forceFill(['termsconditions_consented' => false])->save();
    $this->withHeaders($headers)->getJson("/api/v1/donor/blood-requests/{$request->getKey()}")->assertForbidden();
});
