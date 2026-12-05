<?php

use App\Actions\BlockProfileAction;
use App\Enums\AccountRole;
use App\Filament\Donor\Pages\Notifications as DonorNotifications;
use App\Filament\Notifications\CustomDatabaseNotifications;
use App\Models\BloodRequest;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as T;

function donorInboxUser(): User
{
    $user = User::factory()->create([
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);
    DonorAccount::factory()->create(['user_id' => $user->id, 'active_status' => 'ACTIVE']);
    T::donor($user->profile);

    return $user->fresh();
}

/** @param array<string, mixed> $payload */
function donorInboxNotice(User $user, string $code, array $payload = [], AccountRole $role = AccountRole::Donor): NotificationAudience
{
    $notification = Notification::query()->create([
        'type' => NotificationType::query()->where('code', $code)->firstOrFail()->id,
        'notification' => $payload,
        'created_at' => now(),
    ]);

    return NotificationAudience::query()->create([
        'user_id' => $user->id,
        'notification_id' => $notification->id,
        'role' => $role,
        'read' => false,
    ]);
}

function donorInboxDevice(User $user): string
{
    $id = 'inbox-device-'.$user->id;
    UserTrustedDevice::query()->create([
        'user_id' => $user->id,
        'device_id' => $id,
        'platform' => 'WEB',
        'trusted_at' => now(),
    ]);

    return $id;
}

function donorInboxRequest(bool $published = true, string $bloodType = 'O'): BloodRequest
{
    $facility = T::facility('Inbox Bank '.Str::uuid());
    $staff = T::staff(T::user(T::profile()), $facility);

    $request = T::request($facility, $staff, $bloodType, 'POSITIVE', $published);
    T::requestUnit($request);

    return $request;
}

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    Filament::setTenant(null);
});

it('renders the donor bell with unread counts and escaped content', function (): void {
    $this->freezeTime();
    $user = donorInboxUser();
    $old = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH', [
        'message' => 'Older request',
        'patient_name' => 'Private patient identity',
        'hiv_ag_ab' => 'Private clinical result',
        'url' => 'https://example.com/untrusted-destination',
    ]);
    $old->notification->update(['created_at' => now()->subMinute()]);
    $new = donorInboxNotice($user, 'DEVICE_TRUSTED', ['message' => '<script>alert("inbox")</script>'], AccountRole::All);
    $staff = donorInboxNotice($user, 'DRIVE_PARTNER_INVITED', ['message' => 'Private staff notice'], AccountRole::BloodBankStaff);
    $allOperational = donorInboxNotice($user, 'DRIVE_REMINDER', ['message' => 'Other audience'], AccountRole::All);
    $other = donorInboxNotice(donorInboxUser(), 'BLOOD_REQUEST_MATCH', ['message' => 'Other donor']);
    $inactive = donorInboxNotice($user, 'PASSWORD_RESET_COMPLETED', ['message' => 'Inactive type'], AccountRole::All);
    $inactive->notification->type()->update(['active' => false]);
    $this->actingAs($user, 'donor')->withCookie('device_id', donorInboxDevice($user));

    expect($this->get('/donor/home')->assertOk()->getContent())->toContain(CustomDatabaseNotifications::class);

    $bell = Livewire::test(CustomDatabaseNotifications::class)
        ->assertSee('Older request')
        ->assertDontSee('Private staff notice')
        ->assertDontSee('Other audience')
        ->assertDontSee('Other donor')
        ->assertDontSee('Inactive type')
        ->assertDontSee('Private patient identity')
        ->assertDontSee('Private clinical result')
        ->assertDontSee('https://example.com/untrusted-destination');

    expect($bell->html())->not->toContain('<script>alert("inbox")</script>');
    expect($bell->instance()->getUnreadNotificationsCount())->toBe(2);
    expect($bell->instance()->getNotifications()->modelKeys())->toBe([$new->id, $old->id]);
});

it('retains a delivered request match in the bell after refresh and reading', function (): void {
    $user = donorInboxUser();
    $request = donorInboxRequest();
    $notification = app(NotificationService::class)->create(
        'BLOOD_REQUEST_MATCH',
        ['request_id' => $request->id, 'message' => 'A matching published blood request'],
        [new NotificationRecipient($user, AccountRole::Donor)],
    );
    $receipt = NotificationAudience::query()->where('notification_id', $notification->id)->sole();
    $this->actingAs($user, 'donor')->withCookie('device_id', donorInboxDevice($user));

    $bell = Livewire::test(CustomDatabaseNotifications::class);
    expect($bell->instance()->getNotifications()->modelKeys())->toBe([$receipt->id]);
    expect($bell->instance()->getNotification($receipt)->getDuration())->toBe('persistent');
    $bell->call('$refresh')->call('markNotificationAsRead', (string) $receipt->id)->call('$refresh');
    expect($bell->instance()->getNotifications()->modelKeys())->toBe([$receipt->id]);
    $this->get('/donor/home')->assertOk();
    expect(Livewire::test(CustomDatabaseNotifications::class)->instance()->getNotifications()->modelKeys())->toBe([$receipt->id]);
    expect($receipt->fresh()->read)->toBeTrue();
});

it('marks a selected donor notice and leaves another donor unchanged', function (): void {
    $user = donorInboxUser();
    $own = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH');
    $other = donorInboxNotice(donorInboxUser(), 'BLOOD_REQUEST_MATCH');
    $this->actingAs($user, 'donor');

    Livewire::test(CustomDatabaseNotifications::class)->call('markNotificationAsRead', (string) $own->id);

    expect($own->fresh()->read)->toBeTrue();
    expect($other->fresh()->read)->toBeFalse();
    expect(Livewire::test(CustomDatabaseNotifications::class)->instance()->getUnreadNotificationsCount())->toBe(0);
});

it('marks all visible donor notices without touching excluded audiences', function (): void {
    $user = donorInboxUser();
    $donor = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH');
    $security = donorInboxNotice($user, 'DEVICE_TRUSTED', [], AccountRole::All);
    $staff = donorInboxNotice($user, 'DRIVE_PARTNER_INVITED', [], AccountRole::BloodBankStaff);
    $other = donorInboxNotice(donorInboxUser(), 'BLOOD_REQUEST_MATCH');
    $this->actingAs($user, 'donor');

    Livewire::test(CustomDatabaseNotifications::class)->call('markAllNotificationsAsRead');

    expect($donor->fresh()->read)->toBeTrue();
    expect($security->fresh()->read)->toBeTrue();
    expect($staff->fresh()->read)->toBeFalse();
    expect($other->fresh()->read)->toBeFalse();
});

it('scopes bell read controls to the donor\'s own inbox (R6.1)', function (): void {
    $user = donorInboxUser();
    $own = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH');
    $staff = donorInboxNotice($user, 'DRIVE_PARTNER_INVITED', [], AccountRole::BloodBankStaff);
    $other = donorInboxNotice(donorInboxUser(), 'BLOOD_REQUEST_MATCH');
    $this->actingAs($user, 'donor');
    $bell = Livewire::test(CustomDatabaseNotifications::class);

    $bell->call('markNotificationAsRead', (string) $staff->id)
        ->call('markNotificationAsRead', (string) $other->id)
        ->call('markNotificationAsRead', (string) $own->id);
    expect($own->fresh()->read)->toBeTrue();
    expect($staff->fresh()->read)->toBeFalse();
    expect($other->fresh()->read)->toBeFalse();
    $bell->call('markNotificationAsUnread', (string) $own->id);
    expect($own->fresh()->read)->toBeFalse();
    $bell->call('markAllNotificationsAsRead');
    expect($own->fresh()->read)->toBeTrue();
    expect($staff->fresh()->read)->toBeFalse();
});

it('hides a notice a donor deletes, from their inbox only, and keeps its receipt for the quiet period (R6.1, R6.3)', function (): void {
    $user = donorInboxUser();
    $gone = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH', ['message' => 'Delete this donor notice']);
    $kept = donorInboxNotice($user, 'DEVICE_TRUSTED', ['message' => 'Keep this donor notice'], AccountRole::All);
    $staff = donorInboxNotice($user, 'DRIVE_PARTNER_INVITED', ['message' => 'Staff role notice'], AccountRole::BloodBankStaff);
    $other = donorInboxNotice(donorInboxUser(), 'BLOOD_REQUEST_MATCH', ['message' => 'Other donor notice']);
    $latest = $gone->notification->created_at;
    $this->actingAs($user, 'donor');
    $bell = Livewire::test(CustomDatabaseNotifications::class);

    $bell->call('deleteNotification', (string) $gone->id)
        // Another donor's notice and a staff-role one are not the donor's to delete.
        ->call('deleteNotification', (string) $other->id)
        ->call('deleteNotification', (string) $staff->id);

    expect($gone->fresh()->dismissed_at)->not->toBeNull()
        ->and($kept->fresh()->dismissed_at)->toBeNull()
        ->and($other->fresh()->dismissed_at)->toBeNull()
        ->and($staff->fresh()->dismissed_at)->toBeNull();

    // The receipt is still there, so what the eligibility reminder reads as the latest notice received has not moved.
    $this->assertModelExists($gone);
    expect(Notification::query()->whereHas('audience', fn ($query) => $query->where('user_id', $user->id))->max('created_at'))
        ->toEqual($latest->format('Y-m-d H:i:s'));
});

it('hides every donor notice with Delete all, and nothing that is not the donor\'s (R6.1, R6.3)', function (): void {
    $user = donorInboxUser();
    $first = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH');
    $second = donorInboxNotice($user, 'DEVICE_TRUSTED', [], AccountRole::All);
    $staff = donorInboxNotice($user, 'DRIVE_PARTNER_INVITED', [], AccountRole::BloodBankStaff);
    $other = donorInboxNotice(donorInboxUser(), 'BLOOD_REQUEST_MATCH');
    $this->actingAs($user, 'donor');

    $bell = Livewire::test(CustomDatabaseNotifications::class)->call('clearNotifications');

    expect($first->fresh()->dismissed_at)->not->toBeNull()
        ->and($second->fresh()->dismissed_at)->not->toBeNull()
        ->and($staff->fresh()->dismissed_at)->toBeNull()
        ->and($other->fresh()->dismissed_at)->toBeNull()
        ->and($bell->instance()->getUnreadNotificationsCount())->toBe(0)
        ->and($bell->instance()->getNotifications()->count())->toBe(0);
});
it('opens a published request inside the donor panel after its status changes', function (string $status): void {
    $user = donorInboxUser();
    $request = donorInboxRequest();
    $notice = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH', ['request_id' => $request->id]);
    $request->update(['status' => $status, 'patient_name' => 'PrivateNotificationPatientSentinel']);
    $this->actingAs($user, 'donor')->withCookie('device_id', donorInboxDevice($user));
    $url = route('filament.donor.resources.open-requests.view', ['record' => $request->id]);

    $this->get($url)->assertOk()->assertSee($request->id)->assertDontSee('PrivateNotificationPatientSentinel');
    Livewire::test(CustomDatabaseNotifications::class)->call('openNotification', (string) $notice->id)->assertRedirect($url);
})->with(['pending' => 'PENDING', 'cancelled' => 'CANCELLED', 'completed' => 'DONE']);

it('shows an unavailable message for an inaccessible request notification', function (string $case): void {
    $user = donorInboxUser();
    $request = donorInboxRequest();
    $notice = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH', ['request_id' => $request->id]);
    match ($case) {
        'unpublished' => $request->update(['published_at' => null]),
        'incompatible' => $user->donor()->update(['blood_type' => 'A']),
        'deleted' => tap($request->units()->delete(), fn () => $request->delete()),
        'malformed' => $notice->notification->update(['notification' => ['request_id' => ['url' => 'https://example.com']]]),
        'missing' => $notice->notification->update(['notification' => []]),
    };
    $this->actingAs($user, 'donor');

    Livewire::test(CustomDatabaseNotifications::class)->call('openNotification', (string) $notice->id)
        ->assertNotified('This is no longer available.')->assertNoRedirect();
})->with(['unpublished', 'incompatible', 'deleted', 'malformed', 'missing']);

it('opens drive notices and eligibility reminders at their donor destinations', function (string $code, string $route): void {
    $user = donorInboxUser();
    $notice = donorInboxNotice($user, $code, ['url' => 'https://example.com/untrusted']);
    $this->actingAs($user, 'donor');

    $bell = Livewire::test(CustomDatabaseNotifications::class);
    expect($bell->instance()->destinationLabel($bell->instance()->getNotifications()->first()))->not->toBeNull();
    $bell->call('openNotification', (string) $notice->id)->assertRedirect(route($route));
})->with([
    'eligibility' => ['DONATION_ELIGIBLE', 'filament.donor.pages.home'],
    'drive reminder' => ['DRIVE_REMINDER', 'filament.donor.pages.blood-drives'],
    'drive cancellation' => ['DRIVE_CANCELLED', 'filament.donor.pages.blood-drives'],
    'drive reschedule' => ['DRIVE_RESCHEDULED', 'filament.donor.pages.blood-drives'],
    'drive revert' => ['DRIVE_CANCELLATION_REVERTED', 'filament.donor.pages.blood-drives'],
]);

it('rejects a forged bell destination from another user or role', function (string $audience): void {
    $user = donorInboxUser();
    $target = donorInboxNotice($audience === 'other user' ? donorInboxUser() : $user, 'BLOOD_REQUEST_MATCH', [],
        $audience === 'staff role' ? AccountRole::BloodBankStaff : AccountRole::Donor);
    $this->actingAs($user, 'donor');

    Livewire::test(CustomDatabaseNotifications::class)->call('openNotification', (string) $target->id)->assertNotFound();
})->with(['other user', 'staff role']);

/** The browser returns the server-signed snapshot from the real panel and bell. */
function donorInboxSnapshot(string $html, string $class): string
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
    foreach ($matches[1] as $encoded) {
        $snapshot = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (json_decode($snapshot, true)['memo']['name'] === $class) {
            return $snapshot;
        }
    }

    throw new LogicException('The donor page did not render the requested signed snapshot.');
}

it('marks donor notices through a signed browser request', function (): void {
    $user = donorInboxUser();
    $notice = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH');
    $this->actingAs($user, 'donor')->withCookie('device_id', donorInboxDevice($user));
    $snapshot = donorInboxSnapshot($this->get('/donor/home')->assertOk()->getContent(), CustomDatabaseNotifications::class);

    $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [[
                'method' => 'markAllNotificationsAsRead',
                'params' => [],
                'path' => '',
            ]],
        ]],
    ], ['X-Livewire' => 'true'])->assertOk();

    expect($notice->fresh()->read)->toBeTrue();
});

it('keeps the bell empty while a donor has an outstanding account gate', function (string $gate): void {
    $user = donorInboxUser();
    $notice = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH');
    match ($gate) {
        'terms' => $user->update(['termsconditions_consented' => false]),
        'password' => $user->update(['require_pw_change' => true]),
        'deactivated' => $user->donorAccount()->update(['active_status' => 'DEACTIVATED']),
    };
    $this->actingAs($user->fresh(), 'donor');

    $bell = Livewire::test(CustomDatabaseNotifications::class);
    expect($bell->instance()->getUnreadNotificationsCount())->toBe(0);
    expect($bell->instance()->getNotifications())->toHaveCount(0);
    $bell->call('markAllNotificationsAsRead');
    expect($notice->fresh()->read)->toBeFalse();
})->with(['terms', 'password', 'deactivated']);

it('enforces donor account gates on panel loads and signed read actions', function (string $gate, string $route): void {
    $this->freezeTime();
    $user = donorInboxUser();
    $notice = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH', ['message' => 'Protected notification body']);
    $this->actingAs($user, 'donor')->withCookie('device_id', donorInboxDevice($user));
    $snapshot = donorInboxSnapshot($this->get('/donor/home')->assertOk()->getContent(), CustomDatabaseNotifications::class);
    match ($gate) {
        'terms' => $user->update(['termsconditions_consented' => false]),
        'password' => $user->update(['require_pw_change' => true]),
        'deactivated' => $user->donorAccount()->update(['active_status' => 'DEACTIVATED']),
        'suspended' => $user->donorAccount()->update(['active_status' => 'SUSPENDED']),
        'blocked' => app(BlockProfileAction::class)->handle($user->profile),
        'device' => UserTrustedDevice::query()->where('user_id', $user->id)->delete(),
    };
    $this->travel(6)->minutes();
    $this->actingAs($user->fresh(), 'donor');

    $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['method' => 'markAllNotificationsAsRead', 'params' => [], 'path' => '']],
        ]],
    ], ['X-Livewire' => 'true'])->assertRedirect(route($route))->assertDontSee('Protected notification body');
    expect($notice->fresh()->read)->toBeFalse();
    $this->actingAs($user->fresh(), 'donor')->get('/donor/home')->assertRedirect(route($route));
})->with([
    'terms' => ['terms', 'filament.donor.pages.accept-terms'],
    'password' => ['password', 'filament.donor.auth.profile'],
    'deactivated' => ['deactivated', 'filament.donor.pages.reactivate-account'],
    'suspended' => ['suspended', 'filament.donor.auth.login'],
    'blocked' => ['blocked', 'filament.donor.auth.login'],
    'device' => ['device', 'filament.donor.auth.login'],
]);

it('lists every notice in the donor\'s inbox on its Notifications page, read or not, and no one else\'s (R6.1)', function (): void {
    $user = donorInboxUser();
    $read = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH', ['message' => 'Already read notice']);
    $read->update(['read' => true]);
    $unread = donorInboxNotice($user, 'DEVICE_TRUSTED', ['message' => 'Unread security notice'], AccountRole::All);
    $staff = donorInboxNotice($user, 'DRIVE_PARTNER_INVITED', ['message' => 'Private staff notice'], AccountRole::BloodBankStaff);
    $other = donorInboxNotice(donorInboxUser(), 'BLOOD_REQUEST_MATCH', ['message' => 'Other donor notice']);
    $this->actingAs($user, 'donor')->withCookie('device_id', donorInboxDevice($user));

    // Reached through the panel, so its account gates apply as to any donor page.
    $this->get(DonorNotifications::getUrl())->assertOk();

    Livewire::test(DonorNotifications::class)
        ->assertCanSeeTableRecords([$unread, $read])
        ->assertCanNotSeeTableRecords([$staff, $other])
        ->callTableAction('markRead', $unread);

    expect($unread->fresh()->read)->toBeTrue()
        ->and($staff->fresh()->read)->toBeFalse()
        ->and($other->fresh()->read)->toBeFalse();
});

it('lets the donor delete from the Notifications page by hiding, never removing the receipt (R6.1, R6.3)', function (): void {
    $user = donorInboxUser();
    $gone = donorInboxNotice($user, 'BLOOD_REQUEST_MATCH', ['message' => 'Page notice to delete']);
    $kept = donorInboxNotice($user, 'DEVICE_TRUSTED', ['message' => 'Page notice to keep'], AccountRole::All);
    $other = donorInboxNotice(donorInboxUser(), 'BLOOD_REQUEST_MATCH');
    $this->actingAs($user, 'donor')->withCookie('device_id', donorInboxDevice($user));

    Livewire::test(DonorNotifications::class)
        ->callTableAction('delete', $gone)
        ->assertCanNotSeeTableRecords([$gone, $other])
        ->assertCanSeeTableRecords([$kept]);

    // Hidden, not removed: the receipt stays for the quiet period.
    expect($gone->fresh()->dismissed_at)->not->toBeNull()
        ->and($kept->fresh()->dismissed_at)->toBeNull();

    Livewire::test(DonorNotifications::class)
        ->callAction('deleteAll')
        ->assertCanNotSeeTableRecords([$kept]);

    expect($kept->fresh()->dismissed_at)->not->toBeNull()
        ->and($other->fresh()->dismissed_at)->toBeNull();
});
