<?php

use App\Filament\Donor\Pages\DonorProfile\History;
use App\Http\Middleware\ThrottleDonorRequests;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Tests\Support\DonorRequestTestSupport as DonorFixtures;

beforeEach(function (): void {
    Route::middleware(['web', ThrottleDonorRequests::class])
        ->get('/donor-interaction-probe', fn () => response()->noContent());
    Filament::setCurrentPanel(Filament::getPanel('donor'));
});

it('returns 429 across donor pages after a burst and recovers after ten seconds', function (): void {
    $this->freezeTime();
    $user = DonorFixtures::donor('O');
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $this->get('/donor-interaction-probe')->assertNoContent();
    }

    $this->get(History::getUrl(panel: 'donor'))
        ->assertTooManyRequests()->assertHeader('Retry-After', '10');
    $this->travel(10)->seconds();
    $this->get(History::getUrl(panel: 'donor'))->assertOk()
        ->assertSee('debounce.500ms', false);
});

it('limits sustained traffic even when each burst stays within its allowance', function (): void {
    $this->freezeTime();
    $this->actingAs(DonorFixtures::donor('O'), 'donor');

    for ($window = 0; $window < 6; $window++) {
        if ($window > 0) {
            $this->travel(9)->seconds();
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->get('/donor-interaction-probe')->assertNoContent();
        }

        $this->travel(1)->seconds();
    }

    $this->travel(8)->seconds();
    $this->get('/donor-interaction-probe')->assertTooManyRequests()->assertHeader('Retry-After', '1');
    $this->travel(1)->seconds();
    $this->get('/donor-interaction-probe')->assertNoContent();
});

it('keeps donor quotas separate for people sharing the same IP', function (): void {
    $this->freezeTime();
    $this->actingAs(DonorFixtures::donor('O'), 'donor');

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $this->get('/donor-interaction-probe')->assertNoContent();
    }

    $this->get('/donor-interaction-probe')->assertTooManyRequests();
    $this->actingAs(DonorFixtures::donor('O'), 'donor');
    $this->get('/donor-interaction-probe')->assertNoContent();
});

it('throttles signed Livewire updates before applying a donor filter', function (): void {
    $this->freezeTime();
    $user = DonorFixtures::donor('O');
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);
    $html = $this->get(History::getUrl(panel: 'donor'))->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);
    $snapshot = collect($matches[1])->map(fn (string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5))
        ->first(fn (string $value): bool => json_decode($value, true)['memo']['name'] === History::class);
    expect($snapshot)->toBeString();

    for ($attempt = 0; $attempt < 19; $attempt++) {
        $this->get('/donor-interaction-probe')->assertNoContent();
    }

    $payload = ['components' => [[
        'snapshot' => $snapshot,
        'updates' => ['outcome' => 'deferred'],
        'calls' => [],
    ]]];
    $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), $payload, ['X-Livewire' => 'true'])
        ->assertTooManyRequests()->assertHeader('Retry-After', '10');

    $this->travel(10)->seconds();
    $response = $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), $payload, ['X-Livewire' => 'true'])->assertOk();
    expect(json_decode($response->json('components.0.snapshot'), true)['data']['outcome'])->toBe('deferred');
});

it('allows donors to log out after exhausting their quota', function (): void {
    $this->freezeTime();
    $user = DonorFixtures::donor('O');
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $this->get('/donor-interaction-probe')->assertNoContent();
    }

    $this->post(route('filament.donor.auth.logout'))->assertRedirect();
    $this->assertGuest('donor');
});

it('limits every donor panel action to ten a minute, and no other panel\'s', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    expect(Action::make('probe')->getRateLimit())->toBe(10);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    expect(Action::make('probe')->getRateLimit())->toBeNull();
});
it('renders the reactivation button with a one second click throttle and loading guard', function (): void {
    $user = DonorFixtures::donor('O');
    $user->donorAccount()->update(['active_status' => 'DEACTIVATED']);
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);

    $this->get('/donor/reactivate-account')
        ->assertSee('wire:click.throttle.1000ms="reactivate"', false)
        ->assertSee('wire:loading.attr="disabled"', false);
});

it('leaves staff action rate limits unchanged', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    expect(Action::make('staffAction')->getRateLimit())->toBeNull();
});
