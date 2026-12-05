<?php

use App\Services\Geocoding\GeocodingUnavailableException;
use App\Services\Geocoding\NominatimGeocoder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;

/*
 * R3.6 — address search and reverse lookup against Nominatim, built to the
 * public instance's usage policy (about 1 request/second, an identifying
 * User-Agent, cached results) with AGENTS.md 6.2 retry/backoff.
 */

beforeEach(function (): void {
    Cache::flush();
    RateLimiter::clear('nominatim:global');
    config(['services.nominatim.base_url' => 'https://nominatim.test', 'services.nominatim.user_agent' => 'AimaOrmocTest/1.0']);
    Sleep::fake();
});

function nominatimHit(string $name = 'Ormoc District Hospital, Ormoc, Leyte', float $lat = 11.0226196, float $lon = 124.6031503): array
{
    return ['display_name' => $name, 'lat' => (string) $lat, 'lon' => (string) $lon];
}

it('returns labelled coordinates for a search (R3.6)', function (): void {
    Http::fake(['nominatim.test/search*' => Http::response([nominatimHit()])]);

    expect(app(NominatimGeocoder::class)->search('Ormoc District Hospital'))->toBe([
        ['label' => 'Ormoc District Hospital, Ormoc, Leyte', 'lat' => 11.02262, 'lng' => 124.60315],
    ]);
});

it('restricts the search to the Philippines and identifies the app (R3.6)', function (): void {
    Http::fake(['nominatim.test/search*' => Http::response([])]);

    app(NominatimGeocoder::class)->search('Gatchalian');

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('User-Agent', 'AimaOrmocTest/1.0')
        && $request['countrycodes'] === 'ph'
        && $request['q'] === 'Gatchalian');
});

it('does not call the provider for a query under three characters (R3.6)', function (): void {
    Http::fake();

    expect(app(NominatimGeocoder::class)->search('ab'))->toBe([]);

    Http::assertNothingSent();
});

it('caches a search so the same query is not sent twice (R3.6)', function (): void {
    Http::fake(['nominatim.test/search*' => Http::response([nominatimHit()])]);

    app(NominatimGeocoder::class)->search('Ormoc District Hospital');
    RateLimiter::clear('nominatim:global');
    app(NominatimGeocoder::class)->search('  ormoc   district hospital ');

    Http::assertSentCount(1);
});

it('reverse-geocodes a pin to an address label (R3.6)', function (): void {
    Http::fake(['nominatim.test/reverse*' => Http::response(['display_name' => 'San Pablo Street, Ormoc City'])]);

    expect(app(NominatimGeocoder::class)->reverse(11.004237, 124.61129))->toBe('San Pablo Street, Ormoc City');
});

it('returns no label when the reverse lookup has nothing (R3.6)', function (): void {
    Http::fake(['nominatim.test/reverse*' => Http::response(['error' => 'Unable to geocode'])]);

    expect(app(NominatimGeocoder::class)->reverse(11.0, 124.6))->toBeNull();
});

it('retries a transient 5xx with backoff and then succeeds (AGENTS 6.2)', function (): void {
    Http::fake(['nominatim.test/search*' => Http::sequence()
        ->push('', 503)
        ->push('', 503)
        ->push([nominatimHit()]),
    ]);

    expect(app(NominatimGeocoder::class)->search('Ormoc District Hospital'))->toHaveCount(1);

    Http::assertSentCount(3);
    Sleep::assertSleptTimes(2);
});

it('gives up after four attempts and reports the search as unavailable (AGENTS 6.2)', function (): void {
    Http::fake(['nominatim.test/search*' => Http::response('', 500)]);

    expect(fn () => app(NominatimGeocoder::class)->search('Ormoc District Hospital'))
        ->toThrow(GeocodingUnavailableException::class);

    Http::assertSentCount(4);
    Sleep::assertSleptTimes(3);
});

it('does not retry a client error (R3.6)', function (): void {
    Http::fake(['nominatim.test/search*' => Http::response('', 400)]);

    expect(fn () => app(NominatimGeocoder::class)->search('Ormoc District Hospital'))
        ->toThrow(GeocodingUnavailableException::class);

    Http::assertSentCount(1);
});

it('refuses a second request inside the same second (public usage policy, R3.6)', function (): void {
    Http::fake(['nominatim.test/*' => Http::response([nominatimHit()])]);

    app(NominatimGeocoder::class)->search('Ormoc District Hospital');

    expect(fn () => app(NominatimGeocoder::class)->search('Gatchalian Medical Center'))
        ->toThrow(GeocodingUnavailableException::class, 'busy');

    Http::assertSentCount(1);
});

it('limits how many searches one user can run per minute (R3.6)', function (): void {
    Http::fake(['nominatim.test/*' => Http::response([nominatimHit()])]);
    $geocoder = app(NominatimGeocoder::class);

    foreach (range(1, 20) as $i) {
        RateLimiter::clear('nominatim:global');
        $geocoder->search("Hospital number {$i}", userId: 7);
    }

    RateLimiter::clear('nominatim:global');

    expect(fn () => $geocoder->search('One search too many', userId: 7))
        ->toThrow(GeocodingUnavailableException::class, 'Too many');
});

it('serves a repeated search from the cache without spending the rate limit (R3.6)', function (): void {
    Http::fake(['nominatim.test/*' => Http::response([nominatimHit()])]);
    $geocoder = app(NominatimGeocoder::class);

    $geocoder->search('Ormoc District Hospital', userId: 7);

    // Immediately again: the global 1/second slot is taken, but a cached answer
    // never reaches the limiter, so this must not throw.
    foreach (range(1, 30) as $i) {
        expect($geocoder->search('Ormoc District Hospital', userId: 7))->toHaveCount(1);
    }

    Http::assertSentCount(1);
});

it('does not cache a failed lookup, so a retry reaches the provider again (R3.6)', function (): void {
    Http::fake(['nominatim.test/search*' => Http::sequence()->push('', 400)->push([nominatimHit()])]);
    $geocoder = app(NominatimGeocoder::class);

    expect(fn () => $geocoder->search('Ormoc District Hospital'))->toThrow(GeocodingUnavailableException::class);

    RateLimiter::clear('nominatim:global');

    expect($geocoder->search('Ormoc District Hospital'))->toHaveCount(1);
});
