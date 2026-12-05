<?php

use App\Enums\BsfStatus;
use App\Models\BloodRequest;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\BloodRequests\DonorRequestRead;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.4's donor tier, the feed (B89, B120): a signed-in donor lists the open requests their blood can give toward, the
| same list the donor panel's Home and Requests page show (`DonorRequestRead::feedFor`), so the app cannot disagree
| with the web about which request is open or in what order. Each entry is the aggregate card; the request's own page
| (`GET /donor/blood-requests/{reference}`) carries the rest.
*/

const FEED_API_DEVICE = '2b9e4d71-8c35-4f06-b2a8-1d7c5e9a3f40';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();
});

/** @return array{0: User, 1: array<string, string>} */
function feedApiDonor(?string $type = 'O', ?string $rh = 'POSITIVE'): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    Donor::factory()->create(['profile_id' => $user->profile_id, 'blood_type' => $type, 'rh_factor' => $rh]);
    Contact::create([
        'contact' => fake()->unique()->safeEmail(),
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);

    app(DeviceTrustService::class)->trust($user, FEED_API_DEVICE, 'ANDROID', 'Feed test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => FEED_API_DEVICE])->save();

    return [$user->fresh(), ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => FEED_API_DEVICE]];
}

function feedApiRequest(string $type = 'O', string $rh = 'POSITIVE', string $component = 'WHOLE_BLOOD', bool $emergency = false, int $requestedMinutesAgo = 0): BloodRequest
{
    static $sequence = 0;
    $sequence++;

    $facility = T::facility("Feed Bank {$sequence}");
    $staff = T::staff(T::user(T::profile('Feed', "Staff{$sequence}")), $facility, 'ADMINISTRATOR');
    $request = T::request($facility, $staff, bloodType: $type, rhFactor: $rh, published: true);
    T::requestUnit($request, $component, 'PENDING');
    $request->forceFill(['is_emergency' => $emergency, 'requested_at' => now()->subMinutes($requestedMinutesAgo)])->saveQuietly();

    return $request;
}

it('lists the same requests in the same order as the donor panel\'s feed (R7.4, B89)', function (): void {
    [$user, $headers] = feedApiDonor();
    feedApiRequest(requestedMinutesAgo: 30);
    feedApiRequest(requestedMinutesAgo: 90);
    feedApiRequest(emergency: true, requestedMinutesAgo: 10);

    $expected = collect(app(DonorRequestRead::class)->feedFor($user)->items())->pluck('reference')->all();

    $references = collect($this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests')->assertOk()->json('data'))->pluck('reference')->all();

    expect($references)->toBe($expected)->toHaveCount(3);
});

it('puts emergencies first and then the oldest request (R7.4)', function (): void {
    [, $headers] = feedApiDonor();
    $recent = feedApiRequest(requestedMinutesAgo: 5);
    $oldest = feedApiRequest(requestedMinutesAgo: 120);
    $emergency = feedApiRequest(emergency: true, requestedMinutesAgo: 1);

    $references = collect($this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests')->assertOk()->json('data'))->pluck('reference')->all();

    expect($references)->toBe([(string) $emergency->getKey(), (string) $oldest->getKey(), (string) $recent->getKey()]);
});

it('lists only the requests for the donor\'s exact blood type and Rh, none a compatibility chart would have allowed (R7.4)', function (): void {
    [, $headers] = feedApiDonor('O', 'NEGATIVE');
    $same = feedApiRequest('O', 'NEGATIVE', requestedMinutesAgo: 20);
    feedApiRequest('A', 'POSITIVE', 'PACKED_RBC', requestedMinutesAgo: 10);
    feedApiRequest('O', 'POSITIVE', requestedMinutesAgo: 5);

    $entries = $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests')->assertOk()->json('data');

    expect(collect($entries)->pluck('reference')->all())->toBe([(string) $same->getKey()])
        ->and($entries[0])->not->toHaveKey('donor_match');
});
it('lists every published request for a donor with no blood type on file (B89)', function (): void {
    [, $headers] = feedApiDonor(null, null);
    feedApiRequest('A', 'POSITIVE');
    feedApiRequest('B', 'NEGATIVE');

    $entries = $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests')->assertOk()->json('data');

    expect($entries)->toHaveCount(2);
});

it('does not list a request that is unpublished, no longer pending, or from a suspended facility (R3.1, R7.4)', function (): void {
    [, $headers] = feedApiDonor();
    $open = feedApiRequest();
    $unpublished = feedApiRequest(requestedMinutesAgo: 1);
    $unpublished->forceFill(['published_at' => null])->saveQuietly();
    $done = feedApiRequest(requestedMinutesAgo: 2);
    $done->forceFill(['status' => 'DONE'])->saveQuietly();
    $suspended = feedApiRequest(requestedMinutesAgo: 3);
    $suspended->fromBsfVerified->forceFill(['status' => BsfStatus::Suspended])->saveQuietly();

    $references = collect($this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests')->assertOk()->json('data'))->pluck('reference')->all();

    expect($references)->toBe([(string) $open->getKey()]);
});

it('pages the feed ten at a time and says how many there are (R7.4)', function (): void {
    [, $headers] = feedApiDonor();
    foreach (range(1, 12) as $minutes) {
        feedApiRequest(requestedMinutesAgo: $minutes);
    }

    $first = $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests')->assertOk();
    $second = $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests?page=2')->assertOk();
    $beyond = $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests?page=9')->assertOk();

    expect($first->json('data'))->toHaveCount(10)
        ->and($first->json('meta.total'))->toBe(12)
        ->and($first->json('meta.last_page'))->toBe(2)
        ->and($second->json('data'))->toHaveCount(2)
        ->and($beyond->json('data'))->toBe([])
        ->and(array_intersect(array_column($first->json('data'), 'reference'), array_column($second->json('data'), 'reference')))->toBe([]);
});

it('rejects a page that is not a positive whole number (R7.4)', function (): void {
    [, $headers] = feedApiDonor();

    $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests?page=0')->assertUnprocessable();
    $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests?page=abc')->assertUnprocessable();
});

it('carries the card only: no patient, no physician, no slots, no guidance, no handling facility (R7.4, R5.1)', function (): void {
    [, $headers] = feedApiDonor();
    feedApiRequest()->update(['physician' => 'FeedApiPhysicianSentinel']);

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests')->assertOk();
    $entry = $response->json('data.0');

    expect($entry)->toHaveKeys(['reference', 'status', 'status_label', 'facility_name', 'facility_logo_url', 'facility_initials', 'blood_group', 'donations_needed', 'donations_ongoing', 'units_ready_on_site', 'accepts_donations', 'is_emergency'])
        ->and($entry)->not->toHaveKeys(['patient_name', 'physician', 'physician_personnel_id', 'units', 'request_units', 'from_verified_bsf_id', 'guidance', 'donation_locations', 'share_url'])
        ->and(json_encode($response->json()))->not->toContain('Patient')->not->toContain('FeedApiPhysicianSentinel');
});

it('needs a sign-in and the accepted Terms (R1.15)', function (): void {
    [$user, $headers] = feedApiDonor();
    feedApiRequest();

    $this->getJson('/api/v1/donor/blood-requests')->assertUnauthorized();

    $user->forceFill(['termsconditions_consented' => false])->save();
    $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests')->assertForbidden();
});
