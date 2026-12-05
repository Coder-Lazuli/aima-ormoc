<?php

use App\Actions\GrantLiveTrackingConsentAction;
use App\Actions\ReportLiveLocationAction;
use App\Enums\DonorAccountStatus;
use App\Models\Audit;
use App\Models\ConsentedDonorLiveBarangayLoc;
use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

/*
| Live location sharing through the API (R2.4, R2.8, B123, B125, B126a), on the actions the donor panel uses: the donor
| opts in, reports a position, and only the nearest barangay is kept. The position itself is never stored or returned, a
| report is not audited, a location is stored at most once an hour, and withdrawing deletes the shared location and is
| audited. Sharing is a plain toggle: no answer says where the donor is or when it was shared (owner, 2026-11-07).
*/

const SHARING_API_DEVICE = '3a6c8e12-7d49-4b05-9c1f-5e2b0d8a7f36';
const SHARING_SOUTH = ['latitude' => 11.004237, 'longitude' => 124.61129];
const SHARING_COGON = ['latitude' => 11.02262, 'longitude' => 124.60315];

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

/** @return array{0: User, 1: array<string, string>} */
function sharingApiDonor(string $bloodType = 'O'): array
{
    $user = RequestFixtures::donor($bloodType);
    app(DeviceTrustService::class)->trust($user, SHARING_API_DEVICE, 'ANDROID', 'Sharing test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => SHARING_API_DEVICE])->save();

    return [$user, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => SHARING_API_DEVICE]];
}

/** The name of the barangay stored for the one donor in the test, which no answer of the API carries. */
function sharingApiStoredBarangay(): ?string
{
    return ConsentedDonorLiveBarangayLoc::query()->with('liveBarangay')->first()?->liveBarangay->name;
}

it('says only whether sharing is on, and is off before the donor opts in (R2.4)', function (): void {
    [, $headers] = sharingApiDonor();

    $this->withHeaders($headers)->getJson('/api/v1/donor/location-sharing')->assertOk()
        ->assertExactJson(['data' => ['consented' => false]]);
});

it('keeps only the nearest barangay of a reported position, and never the position (R2.4, R2.8)', function (): void {
    [, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $auditCount = Audit::query()->count();

    $response = $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();

    expect($response->json())->toBe(['data' => ['consented' => true]])
        ->and(json_encode($response->json()))->not->toContain('11.004237', '124.61129')
        // A location update is not audited (R2.4).
        ->and(Audit::query()->count())->toBe($auditCount)
        ->and(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(1)
        ->and(sharingApiStoredBarangay())->toBe('Barangay South')
        // Only the barangay is stored: no column of the saved row holds a coordinate.
        ->and(json_encode(ConsentedDonorLiveBarangayLoc::query()->first()->getAttributes()))->not->toContain('11.0042', '124.6112');
});

it('never tells the app where the donor is or when it was shared (R2.8, owner 2026-11-07)', function (): void {
    [, $headers] = sharingApiDonor();
    $opted = $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $reported = $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();
    $read = $this->withHeaders($headers)->getJson('/api/v1/donor/location-sharing')->assertOk();
    $withdrawn = $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => false])->assertOk();

    foreach ([$opted, $reported, $read, $withdrawn] as $answer) {
        expect(json_encode($answer->json()))->not->toContain('barangay', 'Barangay', 'updated_at', 'consented_at', 'Ormoc');
    }
});

it('refreshes the one saved location, once the hour has passed, instead of adding another (R2.8)', function (): void {
    $this->freezeTime();
    [, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();

    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();
    $this->travel(61)->minutes();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_COGON)->assertOk();

    expect(sharingApiStoredBarangay())->toBe('Cogon Combado')
        ->and(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(1);
});

it('refuses a position that is outside the Philippines or not a position, saving nothing (R2.4)', function (array $position, string $field): void {
    [, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();

    $response = $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', $position)->assertUnprocessable();

    expect($response->json("errors.{$field}"))->not->toBeNull()
        ->and(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(0);
})->with([
    'a latitude outside the country' => [['latitude' => 40.7, 'longitude' => 124.6], 'latitude'],
    'a longitude outside the country' => [['latitude' => 11.0, 'longitude' => -73.9], 'longitude'],
    'not numbers' => [['latitude' => 'north', 'longitude' => 'east'], 'latitude'],
    'no longitude' => [['latitude' => 11.0], 'longitude'],
]);

it('says the web sentence for a position outside the Philippines (R2.4)', function (): void {
    [, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();

    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', ['latitude' => 40.7, 'longitude' => 124.6])
        ->assertUnprocessable()
        ->assertJsonPath('errors.latitude.0', 'Location sharing is available only within the Philippines.');
});

it('saves nothing for a donor who has not opted in (R2.4)', function (): void {
    [, $headers] = sharingApiDonor();

    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertUnprocessable();

    expect(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(0);
});

it('deletes the shared location when consent is withdrawn, and audits it (R2.4)', function (): void {
    [, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();
    $auditCount = Audit::query()->count();

    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => false])->assertOk()
        ->assertJsonPath('live_location_consented', false);

    expect(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(0)
        ->and(ConsentedLivetrackingDonorAcc::query()->count())->toBe(0)
        ->and(Audit::query()->count())->toBe($auditCount + 1);
});

it('answers the opt-in with the choice now in force and a sentence for it (R2.4)', function (): void {
    [, $headers] = sharingApiDonor();

    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk()
        ->assertExactJson(['live_location_consented' => true, 'message' => 'Live-location consent saved.']);
});

it('does not let an account that is not active opt in (R2.1, R2.4)', function (DonorAccountStatus $status): void {
    $user = RequestFixtures::donor('O');
    $user->donorAccount->forceFill(['active_status' => $status])->save();

    expect(fn () => app(GrantLiveTrackingConsentAction::class)->handle($user->donorAccount->fresh()))
        ->toThrow(ValidationException::class);
    expect(ConsentedLivetrackingDonorAcc::query()->count())->toBe(0);
})->with([DonorAccountStatus::Deactivated, DonorAccountStatus::Suspended]);

it('allows ten reports a minute as an anti-abuse cap, and again after a minute (R2.4)', function (): void {
    $this->freezeTime();
    [, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();

    for ($report = 0; $report < 10; $report++) {
        $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();
    }
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertStatus(429);

    $this->travel(61)->seconds();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();
});

it('accepts a report within the hour of the last one and changes nothing, with no message to the donor (R2.8)', function (): void {
    $this->freezeTime();
    [, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();
    $storedAt = ConsentedDonorLiveBarangayLoc::query()->firstOrFail()->updated_at->toIso8601String();

    $this->travel(59)->minutes();
    $second = $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_COGON)->assertOk();

    expect($second->json())->toBe(['data' => ['consented' => true]])
        ->and(sharingApiStoredBarangay())->toBe('Barangay South')
        ->and(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(1)
        ->and(ConsentedDonorLiveBarangayLoc::query()->first()->updated_at->toIso8601String())->toBe($storedAt);

    $this->travel(2)->minutes();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_COGON)->assertOk();

    expect(sharingApiStoredBarangay())->toBe('Cogon Combado');
});

it('stores a new location for a donor who turns sharing off and on again within the hour (R2.4, B144)', function (): void {
    $this->freezeTime();
    [, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();

    // Withdrawing deletes the place at once, and turning sharing on again starts afresh: the next report is stored.
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => false])->assertOk();

    expect(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(0);

    $this->travel(3)->seconds();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_COGON)->assertOk()
        ->assertExactJson(['data' => ['consented' => true]]);

    expect(sharingApiStoredBarangay())->toBe('Cogon Combado')
        ->and(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(1);
});

it('lets sharing be turned off and on, but holds back a third change within two seconds, as an anti-abuse cap (R2.4, B144)', function (): void {
    $this->freezeTime();
    [, $headers] = sharingApiDonor();

    // One off-and-on every two seconds: the first two changes go through, a third inside the window is refused.
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => false])->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertStatus(429);

    expect(ConsentedLivetrackingDonorAcc::query()->count())->toBe(0);

    $this->travel(3)->seconds();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();

    expect(ConsentedLivetrackingDonorAcc::query()->count())->toBe(1);
});

it('keeps the toggle limit to each donor, not to the address they share (R2.4, B144)', function (): void {
    $this->freezeTime();
    [, $firstHeaders] = sharingApiDonor();
    $this->withHeaders($firstHeaders)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($firstHeaders)->postJson('/api/v1/donor/consent/live-location', ['consented' => false])->assertOk();

    app('auth')->forgetGuards();
    [, $otherHeaders] = sharingApiDonor('A');

    $this->withHeaders($otherHeaders)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
});

it('still holds back a second report within the hour after a donor has turned sharing off and on (R2.8, B144)', function (): void {
    $this->freezeTime();
    [, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => false])->assertOk();
    $this->travel(3)->seconds();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();

    $this->travel(30)->minutes();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_COGON)->assertOk();

    expect(sharingApiStoredBarangay())->toBe('Barangay South');
});

it('keeps nothing about a donor\'s last report once consent is withdrawn, and the note never holds a place (R2.4, R2.8)', function (): void {
    $this->freezeTime();
    [$user, $headers] = sharingApiDonor();
    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();
    $key = ReportLiveLocationAction::noteKey($user->donorAccount->getKey());

    expect(Cache::has($key))->toBeTrue()
        ->and(json_encode(Cache::get($key)))->not->toContain('11.0042', '124.6112', 'Barangay');

    $this->withHeaders($headers)->postJson('/api/v1/donor/consent/live-location', ['consented' => false])->assertOk();

    expect(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(0)
        ->and(Cache::has($key))->toBeFalse();
});

it('does not let one donor\'s note hold back another donor\'s first report (R2.8)', function (): void {
    $this->freezeTime();
    [, $firstHeaders] = sharingApiDonor();
    $this->withHeaders($firstHeaders)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($firstHeaders)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertOk();

    app('auth')->forgetGuards();
    [, $otherHeaders] = sharingApiDonor('A');

    $this->withHeaders($otherHeaders)->postJson('/api/v1/donor/consent/live-location', ['consented' => true])->assertOk();
    $this->withHeaders($otherHeaders)->postJson('/api/v1/donor/location-sharing/report', SHARING_COGON)->assertOk();

    expect(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(2)
        ->and(ConsentedDonorLiveBarangayLoc::query()->with('liveBarangay')->get()->pluck('liveBarangay.name')->sort()->values()->all())
        ->toBe(['Barangay South', 'Cogon Combado']);
});

it('needs a sign-in and the accepted Terms (R1.15)', function (): void {
    [$user, $headers] = sharingApiDonor();

    $this->getJson('/api/v1/donor/location-sharing')->assertUnauthorized();
    $this->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertUnauthorized();

    $user->forceFill(['termsconditions_consented' => false])->save();
    $this->withHeaders($headers)->getJson('/api/v1/donor/location-sharing')->assertForbidden();
    $this->withHeaders($headers)->postJson('/api/v1/donor/location-sharing/report', SHARING_SOUTH)->assertForbidden();
});
