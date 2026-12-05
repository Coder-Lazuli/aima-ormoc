<?php

use App\Livewire\PushPrompt;
use App\Models\UserWebPushSubscription;
use App\Services\Device\DeviceTrustService;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Logout;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;
use Tests\Support\PushFixtures as Push;

/*
| R6.1 (B176): a donor is asked, once per sign-in, whether to be told of new notifications on this browser. The banner is
| offered only where a push can work (the server has its keys) and this browser is not already on; the donor's "Not now"
| (the banner's close button) is remembered for that sign-in only, so the next sign-in asks again. The browser's own
| permission question is asked only when the donor presses Turn on; whether the browser can be pushed to at all is the
| page's to see, so it is not tested here.
*/

beforeEach(function (): void {
    config([
        'push.web.public_key' => 'public-key',
        'push.web.private_key' => 'private-key',
    ]);
    Filament::setCurrentPanel(Filament::getPanel('donor'));
});

function promptFor($user, string $device = 'this-browser'): Testable
{
    test()->actingAs($user, 'donor');

    return Livewire::withCookie('device_id', $device)->test(PushPrompt::class, ['panel' => 'donor']);
}

it('offers the banner to a donor whose browser is not on push, where the server can send one (R6.1)', function (): void {
    promptFor(RequestFixtures::donor('O'))->assertSet('offered', true);
});

it('does not offer it where the server has no keys to send a browser push (R6.1)', function (?string $public, ?string $private): void {
    config(['push.web.public_key' => $public, 'push.web.private_key' => $private]);

    promptFor(RequestFixtures::donor('O'))->assertSet('offered', false);
})->with([
    'no keys' => [null, null],
    'no private key' => ['public-key', null],
    'no public key' => [null, 'private-key'],
]);

it('does not offer it to a browser that is already on, and still offers it for the donor\'s other browser (R6.1)', function (): void {
    $user = RequestFixtures::donor('O');
    Push::subscription($user, 'this-browser');

    promptFor($user, 'this-browser')->assertSet('offered', false);
    promptFor($user, 'another-browser')->assertSet('offered', true);
});

it('does not offer it to someone who is not signed in as a donor (R6.1)', function (): void {
    Livewire::test(PushPrompt::class, ['panel' => 'donor'])->assertSet('offered', false);
});

it('hides it for the rest of the sign-in when the donor says not now, and asks again at the next sign-in (R6.1)', function (): void {
    $user = RequestFixtures::donor('O');

    promptFor($user)->call('dismiss')->assertSet('offered', false);

    promptFor($user)->assertSet('offered', false);

    event(new Logout('donor', $user));

    promptFor($user)->assertSet('offered', true);
});

it('turns push on for this browser from the banner, and the donor\'s other browsers are not touched (R6.1)', function (): void {
    $user = RequestFixtures::donor('O');
    Push::subscription($user, 'other-browser', 'https://fcm.googleapis.com/fcm/send/other');

    promptFor($user)
        ->call('saveWebPush', Push::browserSubscription('https://fcm.googleapis.com/fcm/send/abc'))
        ->assertSet('webPushOn', true);

    expect(UserWebPushSubscription::query()->where('user_id', $user->id)->pluck('device_id')->sort()->values()->all())
        ->toBe(['other-browser', 'this-browser']);
});

it('does not turn push on from the banner for an address that is not a push service\'s (R6.1)', function (): void {
    promptFor(RequestFixtures::donor('O'))
        ->call('saveWebPush', Push::browserSubscription('https://169.254.169.254/latest'))
        ->assertSet('webPushOn', false);

    expect(UserWebPushSubscription::query()->count())->toBe(0);
});

it('shows the banner on a donor page, but not on the Notifications settings page, which has the same choice in full (R6.1)', function (): void {
    $user = RequestFixtures::donor('O');
    app(DeviceTrustService::class)->trust($user, 'this-browser', 'WEB', 'Chrome on Windows');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'this-browser')
        ->get('/donor/blood-drives')
        ->assertOk()
        ->assertSee('Turn on notifications');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'this-browser')
        ->get('/donor/account-notifications')
        ->assertOk()
        ->assertDontSee('Turn on notifications');
});
