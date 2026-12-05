<?php

use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    config(['app.debug' => false]);

    Route::match(['GET', 'POST'], '/{area}/__public-error/{status}', function (string $area, string $status): never {
        if ($status === '500') {
            throw new RuntimeException('PrivateErrorSentinel');
        }

        throw new HttpException((int) $status, 'PrivateErrorSentinel', headers: ['Retry-After' => '120']);
    });
});

// Status codes, recovery destinations and diagnostic privacy are the contract;
// the exact explanatory wording is not.
it('offers account-free recovery for public HTTP failures', function (int $status): void {
    $this->get('/facilities/__public-error/'.$status)
        ->assertStatus($status)
        ->assertSee('href="'.route('facilities.index').'"', false)
        ->assertSee('href="'.route('home').'"', false)
        ->assertDontSeeText('facility administrator')
        ->assertDontSeeText('PrivateErrorSentinel');
})->with([403, 404, 419, 500, 429, 503]);

it('returns visitors to the relevant public listing after an unavailable detail', function (string $area, string $route, string $label): void {
    $this->get('/'.$area.'/__public-error/404')
        ->assertNotFound()
        ->assertSeeText($label)
        ->assertSee('href="'.route($route).'"', false);
})->with([
    ['blood-drives', 'blood-drives.index', 'Browse blood drives'],
    ['requests', 'requests.index', 'View open requests'],
]);

it('offers retries only for safe GET requests with transient failures', function (int $status): void {
    $this->get('/requests/__public-error/'.$status)
        ->assertStatus($status)
        ->assertSeeText('Try again')
        ->assertSee('href="'.url('/requests/__public-error/'.$status).'"', false);

    $this->post('/requests/__public-error/'.$status)
        ->assertStatus($status)
        ->assertDontSee('href="'.url('/requests/__public-error/'.$status).'"', false);
})->with([500, 503]);

it('asks visitors to wait without offering an immediate rate limit retry', function (): void {
    $this->get('/requests/__public-error/429')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '120')
        ->assertSeeText('Wait before trying again.')
        ->assertDontSeeText('Try again');
});

it('keeps panel recovery pointed at the current panel', function (string $area): void {
    $this->get('/'.$area.'/__public-error/404')
        ->assertNotFound()
        ->assertSeeText('Go to my home page')
        ->assertSee('href="'.url($area).'"', false)
        ->assertSeeText('Go back')
        ->assertDontSeeText('Find facilities');
})->with(['admin', 'facility', 'donor']);
