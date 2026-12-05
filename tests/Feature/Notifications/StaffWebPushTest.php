<?php

use App\Actions\RegisterWebPushSubscriptionAction;
use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Filament\Facility\Pages\Auth\AccountSettings as FacilityAccountSettings;
use App\Filament\Facility\Pages\Notifications as FacilityNotifications;
use App\Filament\Pages\Notifications as AdminNotifications;
use App\Jobs\DeliverNotificationPush;
use App\Livewire\PushPrompt;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use App\Models\UserWebPushSubscription;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use App\Services\Push\PushDelivery;
use App\Services\Push\PushPanel;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\PushFixtures as Push;

/*
| R6.1 (B178, drafted): push to a staff member's or an administrator's browser. A browser is subscribed per panel, and a notice is pushed
| only for what that panel's own list shows the person and they have not read, to a person who can still enter the panel. The push says
| which panel's Notifications page to open. A person's panels in one browser start and end on their own.
*/

/** A person who holds a facility staff account and an app administrator account, as one person can. */
function staffAndAdmin(): User
{
    $user = Push::staff('ADMINISTRATOR');
    Push::addAdminAccount($user);

    return $user->fresh();
}

function deliverPushTo(User $user, int $notificationId): void
{
    app(PushDelivery::class)->deliver($user, $notificationId);
}

function facilityPath(User $user): string
{
    return parse_url(FacilityNotifications::getUrl(panel: 'facility', tenant: $user->bsfStaffAccount->bsfVerified), PHP_URL_PATH);
}

it('pushes a facility staff member\'s browser for a notice of their role, and opens the facility\'s Notifications page (R6.1)', function (): void {
    $user = Push::staff();
    Push::subscription($user, panel: PushPanel::Facility);
    $notice = Push::notice($user, AccountRole::BloodBankStaff, message: 'A unit was reserved for your facility');
    [, $browser] = Push::senders();

    deliverPushTo($user, $notice->id);

    $payload = json_decode($browser->sent[0]['message']->webPayload(), true);

    expect($browser->sent)->toHaveCount(1)
        ->and($payload['url'])->toBe(facilityPath($user))
        ->and($payload['url'])->toContain('/facility/')
        ->and($browser->sent[0]['message']->webPayload())->not->toContain('reserved');
});

it('pushes an app administrator\'s browser and opens the administrator panel\'s Notifications page (R6.1)', function (): void {
    $user = Push::admin();
    Push::subscription($user, panel: PushPanel::Admin);
    $notice = Push::notice($user, AccountRole::AppAdministrator, NotificationCategory::Security);
    [, $browser] = Push::senders();

    deliverPushTo($user, $notice->id);

    expect($browser->sent)->toHaveCount(1)
        ->and(json_decode($browser->sent[0]['message']->webPayload(), true)['url'])
        ->toBe(parse_url(AdminNotifications::getUrl(panel: 'admin'), PHP_URL_PATH));
});

it('pushes a browser only for its own panel\'s role, so one person\'s other panel is not told (R6.1, B170)', function (PushPanel $subscribed, AccountRole $role, int $expected): void {
    $user = staffAndAdmin();
    Push::subscription($user, panel: $subscribed);
    $notice = Push::notice($user, $role);
    [, $browser] = Push::senders();

    deliverPushTo($user, $notice->id);

    expect($browser->sent)->toHaveCount($expected);
})->with([
    'a facility role on the facility panel' => [PushPanel::Facility, AccountRole::BloodBankAdministrator, 1],
    'an administrator notice on the admin panel' => [PushPanel::Admin, AccountRole::AppAdministrator, 1],
    'an administrator notice, browser on the facility panel only' => [PushPanel::Facility, AccountRole::AppAdministrator, 0],
    'a facility notice, browser on the admin panel only' => [PushPanel::Admin, AccountRole::BloodBankStaff, 0],
]);

it('pushes a notice for every role once to a browser that is on two of the person\'s panels (R6.1)', function (): void {
    $user = staffAndAdmin();
    $endpoint = 'https://fcm.googleapis.com/fcm/send/shared-browser';
    Push::subscription($user, 'this-browser', $endpoint, PushPanel::Facility);
    Push::subscription($user, 'this-browser', $endpoint, PushPanel::Admin);
    $notice = Push::notice($user, AccountRole::All, NotificationCategory::Security);
    [, $browser] = Push::senders();

    deliverPushTo($user, $notice->id);

    expect($browser->sent)->toHaveCount(1);
});

it('pushes nothing for a notice already read or deleted, or to a staff member who can no longer enter the panel (R6.1)', function (string $case): void {
    $user = Push::staff();
    Push::subscription($user, panel: PushPanel::Facility);
    $notice = Push::notice($user, AccountRole::BloodBankStaff);
    [, $browser] = Push::senders();

    match ($case) {
        'read' => NotificationAudience::query()->where('notification_id', $notice->id)->update(['read' => true]),
        'deleted' => NotificationAudience::query()->where('notification_id', $notice->id)->delete(),
        'suspended' => $user->bsfStaffAccount->update(['suspended' => true]),
    };

    deliverPushTo($user->fresh(), $notice->id);

    expect($browser->sent)->toBe([]);
})->with(['read', 'deleted', 'suspended']);

it('removes only the panel\'s subscription when the person signs out of it, and each panel on its own (R6.1)', function (): void {
    $user = staffAndAdmin();
    $endpoint = 'https://fcm.googleapis.com/fcm/send/shared-browser';
    Push::subscription($user, 'this-browser', $endpoint, PushPanel::Facility);
    Push::subscription($user, 'this-browser', $endpoint, PushPanel::Admin);
    request()->cookies->set('device_id', 'this-browser');

    event(new Logout('facility', $user));

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->pluck('panel')->all())->toBe([PushPanel::Admin]);

    event(new Logout('web', $user));

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('gives a browser\'s new address to all of the person\'s panels in it, and says whether another panel still needs it when one is turned off (R6.1)', function (): void {
    $user = staffAndAdmin();
    $action = app(RegisterWebPushSubscriptionAction::class);
    $action->register($user, 'this-browser', Push::browserSubscription('https://fcm.googleapis.com/fcm/send/first'), PushPanel::Facility);
    $action->register($user, 'this-browser', Push::browserSubscription('https://fcm.googleapis.com/fcm/send/second'), PushPanel::Admin);

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->pluck('endpoint')->unique()->all())
        ->toBe(['https://fcm.googleapis.com/fcm/send/second'])
        ->and($action->has($user, 'this-browser', PushPanel::Facility))->toBeTrue()
        ->and($action->forget($user, 'this-browser', PushPanel::Facility))->toBeTrue()
        ->and($action->forget($user, 'this-browser', PushPanel::Admin))->toBeFalse();
});

it('asks a staff member once per sign-in, in each panel on its own, and not while the password change or terms are pending (R6.1)', function (): void {
    config(['push.web.public_key' => 'public-key', 'push.web.private_key' => 'private-key']);
    $user = staffAndAdmin();
    $this->actingAs($user, 'facility')->actingAs($user, 'web');
    $prompt = fn(string $panel) => Livewire::withCookie('device_id', 'this-browser')->test(PushPrompt::class, ['panel' => $panel]);

    $prompt('facility')->assertSet('offered', true)->call('dismiss')->assertSet('offered', false);

    // The facility's "Not now" does not answer for the administrator panel, and holds for this sign-in only.
    $prompt('admin')->assertSet('offered', true);
    $prompt('facility')->assertSet('offered', false);

    event(new Logout('facility', $user));

    $prompt('facility')->assertSet('offered', true);

    $user->forceFill(['require_pw_change' => true])->save();

    $prompt('admin')->assertSet('offered', false);
});

it('turns push on and off for the panel from Account Settings, where a staff member finds it, only where the server can send one (R6.1)', function (): void {
    config(['push.web.public_key' => 'public-key', 'push.web.private_key' => 'private-key']);
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $user = Push::staff();
    $this->actingAs($user, 'facility');

    $page = Livewire::withCookie('device_id', 'this-browser')->test(FacilityAccountSettings::class)
        ->assertSee('Turn on push on this browser')
        ->call('saveWebPush', Push::browserSubscription('https://fcm.googleapis.com/fcm/send/abc'))
        ->assertSet('webPushOn', true);

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->pluck('panel')->all())->toBe([PushPanel::Facility]);

    $page->call('removeWebPush')->assertSet('webPushOn', false);

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->exists())->toBeFalse();

    config(['push.web.public_key' => null, 'push.web.private_key' => null]);

    Livewire::test(FacilityAccountSettings::class)->assertDontSee('Turn on push on this browser');
});

it('queues a push for a staff recipient who has a browser on, whatever their contacts, when a notice is created (R6.1)', function (): void {
    Queue::fake();
    $user = Push::staff();
    Push::subscription($user, panel: PushPanel::Facility);
    $type = NotificationType::create(['code' => 'STAFF_PUSH_QUEUE', 'category' => NotificationCategory::Operational, 'description' => 'Queue check', 'active' => true]);

    app(NotificationService::class)->create($type->code, ['message' => 'x'], [new NotificationRecipient($user, AccountRole::BloodBankStaff)]);

    Queue::assertPushed(DeliverNotificationPush::class, fn(DeliverNotificationPush $job): bool => $job->userId === $user->id);
});
