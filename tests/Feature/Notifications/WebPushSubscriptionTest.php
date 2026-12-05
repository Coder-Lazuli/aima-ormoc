<?php

use App\Actions\RegisterWebPushSubscriptionAction;
use App\Actions\RevokeTrustedDeviceAction;
use App\Filament\Donor\Pages\AccountNotifications;
use App\Models\UserTrustedDevice;
use App\Models\UserWebPushSubscription;
use App\Services\Device\DeviceTrustService;
use App\Services\Push\PushPanel;
use App\Services\Push\WebPushEndpoint;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Logout;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;
use Tests\Support\PushFixtures as Push;

/*
| R6.1: a donor turns push on for one browser (B176). The server later posts to the address the browser gave it, so only
| the push services' own addresses are accepted. One subscription per browser; it follows the browser to whoever signs in
| there; signing out of the panel or revoking the device removes it.
*/

it('accepts only https addresses on the push services, never one that would make the server call somewhere else (R6.1)', function (string $endpoint, bool $allowed): void {
    expect(WebPushEndpoint::isAllowed($endpoint))->toBe($allowed);
})->with([
    'Chrome and Edge' => ['https://fcm.googleapis.com/fcm/send/abc', true],
    'Firefox' => ['https://updates.push.services.mozilla.com/wpush/v2/abc', true],
    'Windows' => ['https://wns2-par02p.notify.windows.com/w/?token=abc', true],
    'Safari' => ['https://web.push.apple.com/abc', true],
    'plain http' => ['http://fcm.googleapis.com/fcm/send/abc', false],
    'localhost' => ['https://localhost/x', false],
    'a private address' => ['https://169.254.169.254/latest/meta-data', false],
    'a stranger\'s host' => ['https://push.example.com/x', false],
    'a look-alike host' => ['https://fcm.googleapis.com.evil.example/x', false],
    'a sign-in in the address' => ['https://user:pass@fcm.googleapis.com/x', false],
    'another port' => ['https://fcm.googleapis.com:8443/x', false],
    'not an address' => ['javascript:alert(1)', false],
]);

it('keeps one subscription for the browser, replacing it when the browser subscribes again (R6.1)', function (): void {
    $user = Push::donor();
    $action = app(RegisterWebPushSubscriptionAction::class);

    $action->register($user, 'browser-1', Push::browserSubscription('https://fcm.googleapis.com/fcm/send/first'), PushPanel::Donor);
    $action->register($user, 'browser-1', Push::browserSubscription('https://fcm.googleapis.com/fcm/send/second'), PushPanel::Donor);

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->pluck('endpoint')->all())
        ->toBe(['https://fcm.googleapis.com/fcm/send/second']);
});

it('moves a subscription to the donor now signed in on that browser, so the donor before is no longer pushed to (R6.1)', function (): void {
    [$earlier, $later] = [Push::donor(), Push::donor()];
    $action = app(RegisterWebPushSubscriptionAction::class);
    $action->register($earlier, 'earlier-device', Push::browserSubscription('https://fcm.googleapis.com/fcm/send/shared'), PushPanel::Donor);

    $action->register($later, 'later-device', Push::browserSubscription('https://fcm.googleapis.com/fcm/send/shared'), PushPanel::Donor);

    expect(UserWebPushSubscription::query()->where('endpoint', 'https://fcm.googleapis.com/fcm/send/shared')->pluck('user_id')->all())->toBe([$later->id])
        ->and(UserWebPushSubscription::query()->where('user_id', $earlier->id)->exists())->toBeFalse();
});

it('refuses a subscription whose address is not a push service\'s or whose keys are missing or oversized (R6.1)', function (array $subscription): void {
    $user = Push::donor();

    expect(fn () => app(RegisterWebPushSubscriptionAction::class)->register($user, 'browser-1', $subscription, PushPanel::Donor))
        ->toThrow(ValidationException::class);

    expect(UserWebPushSubscription::query()->count())->toBe(0);
})->with([
    'a stranger\'s address' => [['endpoint' => 'https://push.example.com/x', 'keys' => ['p256dh' => 'p', 'auth' => 'a']]],
    'no keys' => [['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc']],
    'no auth key' => [['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => ['p256dh' => 'p']]],
    'an oversized key' => [['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => ['p256dh' => str_repeat('p', 300), 'auth' => 'a']]],
]);

it('removes this browser\'s subscription when the donor signs out of the panel, and no other browser\'s (R6.1)', function (): void {
    $user = Push::donor();
    Push::subscription($user, 'this-browser', 'https://fcm.googleapis.com/fcm/send/this');
    Push::subscription($user, 'other-browser', 'https://fcm.googleapis.com/fcm/send/other');
    request()->cookies->set('device_id', 'this-browser');

    event(new Logout('donor', $user));

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->pluck('endpoint')->all())
        ->toBe(['https://fcm.googleapis.com/fcm/send/other']);
});

it('keeps the donor\'s subscription when they sign out of a staff panel in the same browser (R6.1, B178)', function (): void {
    $user = Push::donor();
    Push::subscription($user, 'this-browser');
    request()->cookies->set('device_id', 'this-browser');

    event(new Logout('web', $user));

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('removes a browser\'s subscription when the donor revokes that device (R6.1, R1.13)', function (): void {
    $user = Push::donor();
    app(DeviceTrustService::class)->trust($user, 'the-lost-browser', 'WEB', 'Chrome on Windows');
    Push::subscription($user, 'the-lost-browser', 'https://fcm.googleapis.com/fcm/send/lost');
    Push::subscription($user, 'this-browser', 'https://fcm.googleapis.com/fcm/send/this');
    $device = UserTrustedDevice::query()->where('device_id', 'the-lost-browser')->firstOrFail();

    app(RevokeTrustedDeviceAction::class)->handle($user, $device, 'this-browser');

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->pluck('endpoint')->all())
        ->toBe(['https://fcm.googleapis.com/fcm/send/this']);
});

it('turns push on and off for this browser from the notifications page, and says so when asked what is on (R6.1)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');

    $page = Livewire::withCookie('device_id', 'this-browser')->test(AccountNotifications::class)
        ->assertSet('webPushOn', false)
        ->call('saveWebPush', Push::browserSubscription('https://fcm.googleapis.com/fcm/send/abc'))
        ->assertSet('webPushOn', true);

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->where('device_id', 'this-browser')->exists())->toBeTrue();

    $page->call('removeWebPush')->assertSet('webPushOn', false);

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('does not turn push on from the page for an address that is not a push service\'s (R6.1)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');

    Livewire::withCookie('device_id', 'this-browser')->test(AccountNotifications::class)
        ->call('saveWebPush', Push::browserSubscription('https://169.254.169.254/latest'))
        ->assertSet('webPushOn', false);

    expect(UserWebPushSubscription::query()->count())->toBe(0);
});

it('offers the push button only when the server has the keys to send a browser push (R6.1)', function (bool $keys): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $this->actingAs(RequestFixtures::donor('O'), 'donor');
    config()->set('push.web.public_key', $keys ? 'a-public-key' : null);
    config()->set('push.web.private_key', $keys ? 'a-private-key' : null);

    $page = Livewire::test(AccountNotifications::class);

    $keys ? $page->assertSee('Turn on push on this browser') : $page->assertDontSee('Turn on push on this browser');
})->with(['with keys' => [true], 'without keys' => [false]]);
