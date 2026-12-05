<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Models\Audit;
use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Services\Device\DeviceTrustService;
use Database\Seeders\AuditActionTypeSeeder;
use Tests\Support\BloodUnitFixtures as T;

function authenticatedApiDonor(): array
{
    // A donor who has accepted the Terms: until then only the session routes answer (R1.15).
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create([
        'user_id' => $user->id,
        'active_status' => 'ACTIVE',
    ]);
    app(DeviceTrustService::class)->trust(
        $user,
        '65ca3c96-caf0-4518-a985-78bc405b696a',
        'ANDROID',
        'API test device',
    );

    $token = $user->createToken('API feature test');
    $token->accessToken->forceFill([
        'device_id' => '65ca3c96-caf0-4518-a985-78bc405b696a',
    ])->save();

    return [$user, $token->plainTextToken];
}

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
});

it('does not expose a public blood-request directory', function (): void {
    $this->getJson('/api/v1/blood-requests')
        ->assertNotFound();

    $this->getJson('/api/v1/blood-requests/unknown-reference')
        ->assertNotFound();
});

it('returns only the aggregate fields for a known published blood request', function (): void {
    T::seedReferenceData();
    $facility = T::facility('Ormoc Blood Bank');
    $staffUser = T::user(T::profile('Blood', 'Staff'));
    $staff = T::staff($staffUser, $facility, 'ADMINISTRATOR');
    $request = T::request($facility, $staff, published: true);
    T::requestUnit($request, 'WHOLE_BLOOD', 'PENDING');
    T::requestUnit($request, 'PACKED_RBC', 'PENDING');
    T::requestUnit($request, 'WHOLE_BLOOD', 'ON_SITE');

    $this->getJson("/api/v1/blood-requests/{$request->getKey()}")
        ->assertOk()
        ->assertJsonPath('data.reference', (string) $request->getKey())
        ->assertJsonPath('data.donations_needed', 2)
        ->assertJsonPath('data.donations_ongoing', 0)
        ->assertJsonPath('data.units_ready_on_site', 1)
        ->assertJsonMissingPath('data.patient_name')
        ->assertJsonMissingPath('data.units')
        ->assertJsonMissingPath('data.request_units')
        ->assertJsonMissingPath('data.from_verified_bsf_id');
});

it('persists live-location consent and audits its withdrawal through the donor API', function (): void {
    [$user, $token] = authenticatedApiDonor();
    $headers = [
        'Authorization' => "Bearer {$token}",
        'X-Device-Id' => '65ca3c96-caf0-4518-a985-78bc405b696a',
    ];

    $this->withHeaders($headers)
        ->postJson('/api/v1/donor/consent/live-location', ['consented' => true])
        ->assertOk()
        ->assertJsonPath('live_location_consented', true);

    expect(ConsentedLivetrackingDonorAcc::query()
        ->where('donor_acc_id', $user->donorAccount->id)
        ->exists())->toBeTrue();

    $this->withHeaders($headers)
        ->postJson('/api/v1/donor/consent/live-location', ['consented' => false])
        ->assertOk()
        ->assertJsonPath('live_location_consented', false);

    expect(ConsentedLivetrackingDonorAcc::query()
        ->where('donor_acc_id', $user->donorAccount->id)
        ->exists())->toBeFalse()
        ->and(Audit::query()
            ->whereHas('action', fn ($query) => $query->where('code', 'LIVE_TRACKING_CONSENT_WITHDRAWN'))
            ->where('subject_id', $user->id)
            ->exists())->toBeTrue();
});

it('scopes notification reads to the authenticated donor and excludes inactive types', function (): void {
    [$owner, $token] = authenticatedApiDonor();
    $otherUser = User::factory()->create(['status' => 'VERIFIED', 'require_pw_change' => false]);
    NotificationAudience::query()->where('user_id', $owner->id)->delete();
    $type = NotificationType::create([
        'code' => 'API_DONOR_NOTICE',
        'category' => NotificationCategory::Security,
        'description' => 'Account notice',
        'active' => true,
    ]);
    $inactiveType = NotificationType::create([
        'code' => 'API_INACTIVE_NOTICE',
        'category' => NotificationCategory::Security,
        'description' => 'Inactive notice',
        'active' => false,
    ]);
    $ownedNotification = Notification::create([
        'type' => $type->id,
        'notification' => ['message' => 'For owner'],
        'created_at' => now(),
    ]);
    $otherNotification = Notification::create([
        'type' => $type->id,
        'notification' => ['message' => 'For another donor'],
        'created_at' => now()->subMinute(),
    ]);
    $inactiveNotification = Notification::create([
        'type' => $inactiveType->id,
        'notification' => ['message' => 'Hidden'],
        'created_at' => now()->subMinutes(2),
    ]);
    $ownedAudience = NotificationAudience::create([
        'user_id' => $owner->id,
        'notification_id' => $ownedNotification->id,
        'role' => AccountRole::Donor,
        'read' => false,
    ]);
    $otherAudience = NotificationAudience::create([
        'user_id' => $otherUser->id,
        'notification_id' => $otherNotification->id,
        'role' => AccountRole::Donor,
        'read' => false,
    ]);
    $inactiveAudience = NotificationAudience::create([
        'user_id' => $owner->id,
        'notification_id' => $inactiveNotification->id,
        'role' => AccountRole::Donor,
        'read' => false,
    ]);
    $headers = [
        'Authorization' => "Bearer {$token}",
        'X-Device-Id' => '65ca3c96-caf0-4518-a985-78bc405b696a',
    ];

    $this->withHeaders($headers)
        ->getJson('/api/v1/notifications')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $ownedAudience->getKey())
        ->assertJsonPath('data.0.body', 'For owner');

    $this->withHeaders($headers)
        ->postJson('/api/v1/notifications/read-all')
        ->assertOk();

    expect($ownedAudience->fresh()->read())->toBeTrue()
        ->and($otherAudience->fresh()->read())->toBeFalse()
        ->and($inactiveAudience->fresh()->read())->toBeFalse();

    $this->withHeaders($headers)
        ->postJson("/api/v1/notifications/{$otherAudience->getKey()}/read")
        ->assertNotFound();
});
