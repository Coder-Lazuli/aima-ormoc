<?php

use App\Enums\BloodRequestStatus;
use App\Enums\BsfStatus;
use App\Models\BloodRequest;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;
use Tests\Support\BloodUnitFixtures as T;

/*
 * The donor's All requests list (R7.4): every published request from a verified active facility, any blood type and
 * any status, in a stable order. The compatibility-scoped feed and the donor detail endpoint stay unchanged.
 */

const ALL_REQUESTS_API_DEVICE = '8c1a9f34-7d20-4b6e-9f11-2a7c5d8e0b43';

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    T::seedReferenceData();
});

/** @return array{0: User, 1: array<string, string>} */
function allRequestsApiDonor(?string $type = 'O', ?string $rh = 'POSITIVE', bool $terms = true): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => $terms, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    Donor::factory()->create(['profile_id' => $user->profile_id, 'blood_type' => $type, 'rh_factor' => $rh]);
    Contact::create([
        'contact' => fake()->unique()->safeEmail(),
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);

    app(DeviceTrustService::class)->trust($user, ALL_REQUESTS_API_DEVICE, 'ANDROID', 'All requests test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => ALL_REQUESTS_API_DEVICE])->save();

    return [$user->fresh(), ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => ALL_REQUESTS_API_DEVICE]];
}

function allRequestsApiRequest(
    string $type = 'O',
    string $rh = 'POSITIVE',
    bool $published = true,
    string $status = 'PENDING',
    int $minutesAgo = 0,
    bool $paper = false,
    bool $suspended = false,
): BloodRequest {
    static $sequence = 0;
    $sequence++;

    $facility = T::facility("All Requests Bank {$sequence}");
    $staff = T::staff(T::user(T::profile('AllRequests', "Staff{$sequence}")), $facility, 'ADMINISTRATOR');
    $request = T::request(
        $facility,
        $staff,
        bloodType: $type,
        rhFactor: $rh,
        published: $published,
        forUnverifiedFacility: $paper ? T::unverifiedFacility("Paper Station {$sequence}") : null,
    );
    T::requestUnit($request, 'WHOLE_BLOOD', 'PENDING');
    $request->forceFill(['status' => $status, 'requested_at' => now()->subMinutes($minutesAgo)])->saveQuietly();

    if ($suspended) {
        $request->fromBsfVerified->forceFill(['status' => BsfStatus::Suspended])->saveQuietly();
    }

    return $request;
}

it('lists every published request from active facilities in stable oldest-first order', function (): void {
    [, $headers] = allRequestsApiDonor();
    $oldest = allRequestsApiRequest(type: 'A', rh: 'POSITIVE', minutesAgo: 90);
    $middle = allRequestsApiRequest(type: 'O', rh: 'POSITIVE', minutesAgo: 30);
    $newest = allRequestsApiRequest(type: 'B', rh: 'NEGATIVE', minutesAgo: 10);

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests/all')->assertOk();

    expect(collect($response->json('data'))->pluck('reference')->all())
        ->toBe([$oldest->getKey(), $middle->getKey(), $newest->getKey()])
        ->and($response->json('meta.total'))->toBe(3)
        ->and($response->json('meta.per_page'))->toBe(10);
});

it('lists a non-pending published request with its real status', function (): void {
    [, $headers] = allRequestsApiDonor();
    $done = allRequestsApiRequest(status: BloodRequestStatus::Done->value);

    $entry = collect($this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests/all')->assertOk()->json('data'))
        ->firstWhere('reference', $done->getKey());

    expect($entry['status'])->toBe(BloodRequestStatus::Done->value)
        ->and($entry['status_label'])->toBe('Done');
});

it('never lists an unpublished request', function (): void {
    [, $headers] = allRequestsApiDonor();
    allRequestsApiRequest(published: false);

    $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests/all')->assertOk()
        ->assertJsonCount(0, 'data');
});

it('excludes a suspended facility and a paper request', function (): void {
    [, $headers] = allRequestsApiDonor();
    allRequestsApiRequest(suspended: true);
    allRequestsApiRequest(paper: true);
    $kept = allRequestsApiRequest();

    $references = collect($this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests/all')->assertOk()->json('data'))
        ->pluck('reference')->all();

    expect($references)->toBe([$kept->getKey()]);
});

it('shows every published request to a donor with no blood type on file', function (): void {
    [, $headers] = allRequestsApiDonor(null, null);
    allRequestsApiRequest(type: 'A', rh: 'POSITIVE');
    allRequestsApiRequest(type: 'B', rh: 'NEGATIVE');

    $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests/all')->assertOk()
        ->assertJsonCount(2, 'data');
});

it('returns an empty page for a page past the last one', function (): void {
    [, $headers] = allRequestsApiDonor();
    allRequestsApiRequest();

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests/all?page=99')->assertOk();

    expect($response->json('data'))->toBe([])
        ->and($response->json('meta.total'))->toBe(1);
});

it('carries only the aggregate card fields', function (): void {
    [, $headers] = allRequestsApiDonor();
    allRequestsApiRequest();

    $response = $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests/all')->assertOk();

    expect(array_keys($response->json('data.0')))->toEqualCanonicalizing([
        'reference', 'status', 'status_label', 'facility_name', 'facility_logo_url', 'facility_initials', 'blood_group',
        'donations_needed', 'donations_ongoing', 'units_ready_on_site',
        'accepts_donations', 'is_emergency',
    ])
        ->and(json_encode($response->json()))->not->toContain('Requested Patient')
        ->not->toContain('Dr. Lorna Reyes');
});

it('needs a sign-in and the accepted Terms (R1.15)', function (): void {
    [$user, $headers] = allRequestsApiDonor();
    allRequestsApiRequest();

    $this->getJson('/api/v1/donor/blood-requests/all')->assertUnauthorized();

    $user->forceFill(['termsconditions_consented' => false])->save();
    $this->withHeaders($headers)->getJson('/api/v1/donor/blood-requests/all')->assertForbidden();
});
