<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Services\Device\DeviceTrustService;

/*
| R6.1 through the API: the donor's inbox is the donor panel's own (`forDonorPanel`): notices addressed to the donor
| role and the security notices that go to every role, newest first. A user who also holds staff access does not see
| the staff role's notices in the donor app.
*/

const NOTICES_API_DEVICE = '5e2a7c18-9d34-4b60-8f1a-3c7d0e6b2a94';

/** @return array{0: User, 1: array<string, string>} */
function noticesApiDonor(): array
{
    $user = User::factory()->create(['status' => 'VERIFIED', 'termsconditions_consented' => true, 'require_pw_change' => false]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    NotificationAudience::query()->where('user_id', $user->id)->delete();

    app(DeviceTrustService::class)->trust($user, NOTICES_API_DEVICE, 'ANDROID', 'Notices test');
    $token = $user->createToken('donor-mobile-session');
    $token->accessToken->forceFill(['device_id' => NOTICES_API_DEVICE])->save();

    return [$user, ['Authorization' => "Bearer {$token->plainTextToken}", 'X-Device-Id' => NOTICES_API_DEVICE]];
}

function noticesApiNotice(User $user, AccountRole $role, string $message, int $minutesAgo = 0, NotificationCategory $category = NotificationCategory::Operational): NotificationAudience
{
    static $sequence = 0;
    $sequence++;

    $type = NotificationType::create([
        'code' => "API_NOTICE_{$sequence}",
        'category' => $category,
        'description' => "Notice {$sequence}",
        'active' => true,
    ]);
    $notification = Notification::create([
        'type' => $type->id,
        'notification' => ['message' => $message],
        'created_at' => now()->subMinutes($minutesAgo),
    ]);

    return NotificationAudience::create([
        'user_id' => $user->id,
        'notification_id' => $notification->id,
        'role' => $role,
        'read' => false,
    ]);
}

it('lists the donor\'s notices newest first, by when they were created, not by when they were filed (R6.1)', function (): void {
    [$user, $headers] = noticesApiDonor();
    $older = noticesApiNotice($user, AccountRole::Donor, 'older', minutesAgo: 30);
    $newest = noticesApiNotice($user, AccountRole::Donor, 'newest', minutesAgo: 1);
    // Filed last, but created earliest: by the web's order it is the last, not the first.
    $filedLast = noticesApiNotice($user, AccountRole::Donor, 'filed last', minutesAgo: 90);

    $response = $this->withHeaders($headers)->getJson('/api/v1/notifications')->assertOk();

    expect(collect($response->json('data'))->pluck('body')->all())->toBe(['newest', 'older', 'filed last'])
        ->and($response->json('data.0.id'))->toBe((string) $newest->getKey());
});

it('does not show a notice addressed to the donor\'s staff role in the donor app (R6.1)', function (): void {
    [$user, $headers] = noticesApiDonor();
    noticesApiNotice($user, AccountRole::Donor, 'for the donor');
    noticesApiNotice($user, AccountRole::BloodBankStaff, 'for the staff role');
    noticesApiNotice($user, AccountRole::All, 'security for every role', category: NotificationCategory::Security);
    noticesApiNotice($user, AccountRole::All, 'operational for every role');

    $response = $this->withHeaders($headers)->getJson('/api/v1/notifications')->assertOk();

    expect(collect($response->json('data'))->pluck('body')->sort()->values()->all())
        ->toBe(['for the donor', 'security for every role']);
});

it('cannot mark a staff-role notice read from the donor app, nor another donor\'s (R6.1)', function (): void {
    [$user, $headers] = noticesApiDonor();
    [$other] = noticesApiDonor();
    $staffRole = noticesApiNotice($user, AccountRole::BloodBankStaff, 'for the staff role');
    $theirs = noticesApiNotice($other, AccountRole::Donor, 'theirs');

    $this->withHeaders($headers)->postJson("/api/v1/notifications/{$staffRole->getKey()}/read")->assertNotFound();
    $this->withHeaders($headers)->postJson("/api/v1/notifications/{$theirs->getKey()}/read")->assertNotFound();

    expect($staffRole->fresh()->read())->toBeFalse()
        ->and($theirs->fresh()->read())->toBeFalse();
});

it('reads all the donor\'s notices without touching the staff role\'s (R6.1)', function (): void {
    [$user, $headers] = noticesApiDonor();
    $mine = noticesApiNotice($user, AccountRole::Donor, 'mine');
    $staffRole = noticesApiNotice($user, AccountRole::BloodBankStaff, 'staff');

    $this->withHeaders($headers)->postJson('/api/v1/notifications/read-all')->assertOk();

    expect($mine->fresh()->read())->toBeTrue()
        ->and($staffRole->fresh()->read())->toBeFalse();
});

it('marks a notice unread again, as the web does (R6.1)', function (): void {
    [$user, $headers] = noticesApiDonor();
    $notice = noticesApiNotice($user, AccountRole::Donor, 'mine');
    $this->withHeaders($headers)->postJson("/api/v1/notifications/{$notice->getKey()}/read")->assertOk();
    expect($notice->fresh()->read())->toBeTrue();

    $this->withHeaders($headers)->postJson("/api/v1/notifications/{$notice->getKey()}/unread")
        ->assertOk()
        ->assertJsonPath('is_read', false);

    expect($notice->fresh()->read())->toBeFalse();
});

it('leaves a notice the donor deleted out of the donor app, and keeps its receipt (R6.1, R6.3)', function (): void {
    [$user, $headers] = noticesApiDonor();
    $kept = noticesApiNotice($user, AccountRole::Donor, 'kept');
    $deleted = noticesApiNotice($user, AccountRole::Donor, 'deleted on the web');
    $deleted->update(['dismissed_at' => now()]);

    $response = $this->withHeaders($headers)->getJson('/api/v1/notifications')->assertOk();

    expect(collect($response->json('data'))->pluck('body')->all())->toBe(['kept']);
    $this->withHeaders($headers)->postJson("/api/v1/notifications/{$deleted->getKey()}/read")->assertNotFound();
    expect($deleted->fresh())->not->toBeNull();
});
