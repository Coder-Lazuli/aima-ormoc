<?php

namespace App\Services\Geocoding;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * R3.6 — address search and reverse lookup against OpenStreetMap's Nominatim.
 *
 * Built to the public instance's usage policy: a global ceiling of one request
 * per second, a per-user ceiling on top, an identifying User-Agent, cached
 * results, and no autocomplete (callers search on an explicit submit only).
 * Transient failures (429/5xx/connection) retry with exponential backoff and
 * jitter, per AGENTS.md section 6.2.
 */
class NominatimGeocoder
{
    private const COUNTRY = 'ph';

    private const RESULT_LIMIT = 5;

    private const CACHE_SECONDS = 86400;

    private const PER_USER_PER_MINUTE = 20;

    /**
     * @return list<array{label: string, lat: float, lng: float}>
     */
    public function search(string $query, int|string|null $userId = null): array
    {
        $query = trim(preg_replace('/\s+/', ' ', $query) ?? '');

        if (mb_strlen($query) < 3) {
            return [];
        }

        $query = mb_substr($query, 0, 200);

        return Cache::remember('geocode:search:'.sha1(mb_strtolower($query)), self::CACHE_SECONDS, function () use ($query, $userId): array {
            $response = $this->request('/search', [
                'q' => $query,
                'format' => 'jsonv2',
                'countrycodes' => self::COUNTRY,
                'limit' => self::RESULT_LIMIT,
            ], $userId);

            return collect($response->json() ?? [])
                ->filter(fn (mixed $row): bool => is_array($row) && isset($row['lat'], $row['lon'], $row['display_name']))
                ->map(fn (array $row): array => [
                    'label' => (string) $row['display_name'],
                    'lat' => round((float) $row['lat'], 6),
                    'lng' => round((float) $row['lon'], 6),
                ])
                ->values()
                ->all();
        });
    }

    public function reverse(float $lat, float $lng, int|string|null $userId = null): ?string
    {
        $lat = round($lat, 5);
        $lng = round($lng, 5);

        return Cache::remember("geocode:reverse:{$lat}:{$lng}", self::CACHE_SECONDS, function () use ($lat, $lng, $userId): ?string {
            $response = $this->request('/reverse', [
                'lat' => $lat,
                'lon' => $lng,
                'format' => 'jsonv2',
                'zoom' => 18,
            ], $userId);

            $name = $response->json('display_name');

            return is_string($name) && $name !== '' ? $name : null;
        });
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function request(string $path, array $query, int|string|null $userId): Response
    {
        $this->guardRate($userId);

        try {
            return $this->client()->get($path, $query)->throw();
        } catch (ConnectionException|RequestException $e) {
            throw new GeocodingUnavailableException('The address search is unavailable right now. You can still place the pin and type the address by hand.', previous: $e);
        }
    }

    private function guardRate(int|string|null $userId): void
    {
        // The public instance allows about one request per second in total.
        if (! RateLimiter::attempt('nominatim:global', 1, fn (): bool => true, 1)) {
            throw new GeocodingUnavailableException('The address search is busy. Please wait a second and try again.');
        }

        if ($userId !== null && ! RateLimiter::attempt("nominatim:user:{$userId}", self::PER_USER_PER_MINUTE, fn (): bool => true, 60)) {
            throw new GeocodingUnavailableException('Too many address searches. Please wait a minute and try again.');
        }
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.nominatim.base_url'), '/'))
            ->withUserAgent((string) config('services.nominatim.user_agent'))
            ->acceptJson()
            ->timeout(8)
            // Try, wait ~1s, try, wait ~2s, try, wait ~4s, try, then give up
            // (AGENTS.md 6.2), each wait jittered so concurrent callers don't
            // retry in lockstep.
            ->retry(
                array_map(fn (int $base): int => $base + random_int(-250, 250), [1000, 2000, 4000]),
                when: fn (Throwable $e): bool => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError())),
                throw: false,
            );
    }
}
