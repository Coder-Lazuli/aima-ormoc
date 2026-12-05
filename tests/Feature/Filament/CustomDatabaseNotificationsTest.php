<?php

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Filament\Notifications\CustomDatabaseNotifications;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\Profile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

function notificationBellUser(): User
{
    return User::factory()->create([
        'profile_id' => Profile::factory()->create()->id,
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'verified_at' => now(),
    ]);
}

function notificationBellType(string $code, bool $active = true): NotificationType
{
    return NotificationType::create([
        'code' => $code,
        'category' => NotificationCategory::Security,
        'description' => "Description for {$code}",
        'active' => $active,
    ]);
}

function notificationBellNotification(NotificationType $type, string $code): Notification
{
    return Notification::create([
        'type' => $type->id,
        'notification' => ['message' => $code],
        'created_at' => now(),
    ]);
}

function notificationBellAudience(User $user, Notification $notification, AccountRole $role = AccountRole::AppAdministrator): NotificationAudience
{
    return NotificationAudience::create([
        'user_id' => $user->id,
        'notification_id' => $notification->id,
        'role' => $role,
        'read' => false,
    ]);
}

it('loads the facility bell from account settings with a link to the staff facility inbox', function (): void {
    $facility = BsfVerified::factory()->bloodBank()->create();
    $staff = User::factory()->withContact()->create([
        'status' => 'VERIFIED',
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);
    BsfStaffAccount::factory()->create([
        'user_id' => $staff->id,
        'bsf_verified_id' => $facility->id,
    ]);
    $staff->trustedDevices()->create([
        'device_id' => 'facility-bell-device',
        'label' => 'Test device',
        'trusted_at' => now(),
    ]);
    notificationBellAudience(
        $staff,
        notificationBellNotification(notificationBellType('BELL_FACILITY_PROFILE_TEST'), 'Facility staff notice'),
        AccountRole::BloodBankStaff,
    );

    $profile = $this->actingAs($staff, 'facility')
        ->withCookie('device_id', 'facility-bell-device')
        ->get('/facility/profile')
        ->assertOk();

    $document = new DOMDocument;
    @$document->loadHTML($profile->getContent());
    $placeholder = (new DOMXPath($document))->query('//*[@*[name()="wire:snapshot"] and contains(@x-intersect, "__lazyLoad")]')->item(0);
    expect($placeholder)->toBeInstanceOf(DOMElement::class);
    $snapshot = $placeholder->getAttribute('wire:snapshot');
    expect(json_decode($snapshot, true)['memo']['name'])->toBe(CustomDatabaseNotifications::class);
    expect(preg_match("/__lazyLoad\\('([^']+)'\\)/", $placeholder->getAttribute('x-intersect'), $mount))->toBe(1);

    $response = $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['method' => '__lazyLoad', 'params' => [$mount[1]], 'path' => '']],
        ]],
    ], ['X-Livewire' => 'true'])->assertOk();

    $inbox = route('filament.facility.pages.notifications', ['tenant' => $facility->slug]);
    expect($response->json('components.0.effects.html'))
        ->toContain('Facility staff notice')
        ->toContain('href="'.$inbox.'"');
    $this->get($inbox)->assertOk();
});

it('omits the facility inbox link when the staff member has no accessible facility', function (): void {
    $facility = BsfVerified::factory()->bloodBank()->suspended()->create();
    $staff = notificationBellUser();
    BsfStaffAccount::factory()->create([
        'user_id' => $staff->id,
        'bsf_verified_id' => $facility->id,
    ]);
    notificationBellAudience(
        $staff,
        notificationBellNotification(notificationBellType('BELL_NO_ACTIVE_FACILITY_TEST'), 'Account security notice'),
        AccountRole::All,
    );

    $this->actingAs($staff, 'facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));

    Livewire::test(CustomDatabaseNotifications::class)
        ->assertSee('Account security notice')
        ->assertDontSee('See all notifications');
});

it('maps custom audience notifications into Filament database notifications', function (): void {
    $user = notificationBellUser();
    $otherUser = notificationBellUser();
    $type = notificationBellType('BELL_NATIVE_TEST');
    $audience = notificationBellAudience(
        $user,
        notificationBellNotification($type, 'Native notification'),
    );
    notificationBellAudience(
        $user,
        notificationBellNotification(notificationBellType('BELL_NATIVE_INACTIVE_TEST', false), 'Inactive notification'),
    );
    notificationBellAudience(
        $otherUser,
        notificationBellNotification($type, 'Other user notification'),
    );
    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $component = Livewire::test(CustomDatabaseNotifications::class);
    $instance = $component->instance();
    $notifications = $instance->getNotifications();
    $nativeNotification = $instance->getNotification($notifications->first());

    expect($notifications->count())->toBe(1)
        ->and($notifications->first()->data)->toMatchArray([
            'title' => 'Description for BELL_NATIVE_TEST',
            'body' => 'Native notification',
            'status' => 'danger',
        ])
        ->and($instance->getUnreadNotificationsCount())->toBe(1)
        ->and($nativeNotification->toArray())->toMatchArray([
            'title' => 'Description for BELL_NATIVE_TEST',
            'body' => 'Native notification',
            'status' => 'danger',
            'duration' => 'persistent',
        ])
        ->and($nativeNotification->toArray()['actions'][0]['shouldMarkAsRead'])->toBeTrue();

    $component->call('markNotificationAsRead', (string) $audience->getKey());

    expect($audience->fresh()->read)->toBeTrue()
        ->and($instance->getUnreadNotificationsCount())->toBe(0);

    $component->call('markNotificationAsUnread', (string) $audience->getKey());

    expect($audience->fresh()->read)->toBeFalse();

    $component->call('markAllNotificationsAsRead');

    expect($audience->fresh()->read)->toBeTrue();
});

it('retains staff bell deletion controls without removing another users receipts', function (): void {
    $user = notificationBellUser();
    $type = notificationBellType('BELL_STAFF_DELETE_TEST');
    $first = notificationBellAudience($user, notificationBellNotification($type, 'First staff notice'));
    $second = notificationBellAudience($user, notificationBellNotification($type, 'Second staff notice'));
    $other = notificationBellAudience(notificationBellUser(), notificationBellNotification($type, 'Other user notice'));
    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $bell = Livewire::test(CustomDatabaseNotifications::class);
    expect($bell->instance()->clearNotificationsAction()->isHidden())->toBeFalse();
    $bell->call('removeNotification', (string) $first->id);
    $this->assertModelMissing($first);
    $this->assertModelExists($second);
    $bell->call('clearNotifications');
    $this->assertModelMissing($second);
    $this->assertModelExists($other);
});

it('lists the ten latest notices in the staff bell, read or not, newest first (R6.1)', function (): void {
    $user = notificationBellUser();
    $type = notificationBellType('BELL_TEN_TEST');
    $audiences = [];

    foreach (range(1, 12) as $i) {
        $notification = notificationBellNotification($type, sprintf('Notice %02d', $i));
        $notification->update(['created_at' => now()->subMinutes(100 - $i)]);
        $audiences[$i] = notificationBellAudience($user, $notification);
        // Every third is read: reading a notice does not take it out of the list.
        $audiences[$i]->update(['read' => $i % 3 === 0]);
    }

    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $bell = Livewire::test(CustomDatabaseNotifications::class);
    $listed = $bell->instance()->getNotifications();

    expect($listed->count())->toBe(10)
        ->and($listed->modelKeys())->toBe(collect(range(12, 3))->map(fn (int $i): int => $audiences[$i]->id)->all())
        ->and($listed->where('read', true)->count())->toBe(4)
        ->and($bell->instance()->isPaginated())->toBeFalse();
});

it('renders the bell as one element, so Livewire keeps the icon after it loads (R6.1)', function (): void {
    $user = notificationBellUser();
    notificationBellAudience($user, notificationBellNotification(notificationBellType('BELL_ROOT_TEST'), 'A notice'));
    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $html = trim(Livewire::test(CustomDatabaseNotifications::class)->html());

    // Livewire puts its id on the first element. If that is anything but the bell's own wrapper, the trigger falls outside
    // the component and vanishes when the placeholder is replaced.
    expect($html)->toMatch('/^<div[^>]*wire:id=/')
        ->and(substr_count($html, 'wire:id='))->toBe(1);

    $root = new DOMDocument;
    @$root->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>');

    expect($root->getElementsByTagName('body')->item(0)->childNodes->length)->toBe(1);
});

it('lets staff delete a notice from the bell, for themselves only (R6.1)', function (): void {
    $user = notificationBellUser();
    $type = notificationBellType('BELL_DELETE_TEST');
    $mine = notificationBellAudience($user, notificationBellNotification($type, 'Mine to delete'));
    $kept = notificationBellAudience($user, notificationBellNotification($type, 'Mine to keep'));
    $theirs = notificationBellAudience(notificationBellUser(), notificationBellNotification($type, 'Someone else\'s'));
    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $bell = Livewire::test(CustomDatabaseNotifications::class);

    $bell->call('deleteNotification', (string) $mine->id);
    $bell->call('deleteNotification', (string) $theirs->id);

    $this->assertModelMissing($mine);
    $this->assertModelExists($kept);
    $this->assertModelExists($theirs);
});
