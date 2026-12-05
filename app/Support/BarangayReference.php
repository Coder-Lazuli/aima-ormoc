<?php

namespace App\Support;

use App\Models\BarangayRegistered;
use App\Models\CityMunicipalityRegistered;
use App\Models\ProvinceRegistered;
use Closure;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * R2.8 — the static barangay reference file (`barangays.json`) and the on-demand
 * registration of the places actually in use.
 *
 * The file is region -> province -> city/municipality -> barangays (each with a
 * centroid `lat`/`lng`). The region level is not stored anywhere; the
 * "province" level may be an independent or NCR city, so it is treated as
 * province-or-independent-city. The `*_registered` tables hold only places that
 * have been used, so every lookup here goes against the full file and the
 * matching rows are created afterwards.
 */
final class BarangayReference
{
    private const EARTH_RADIUS_KM = 6371.0088;

    /**
     * The whole file as parallel, per-field arrays rather than one associative
     * array per barangay (~42,000 of them): the same data in about half the
     * memory, and the (province, city) pair is stored once per place instead of
     * once per barangay. Built once per process; the decoded JSON is released
     * as soon as it has been flattened.
     *
     * @var array{places: list<array{0: string, 1: string}>, place: list<int>, name: list<string>, lat: list<float>, lng: list<float>}|null
     */
    private static ?array $index = null;

    /** Kilometres per degree of latitude: a lower bound on any great-circle distance. */
    private const KM_PER_DEGREE_LATITUDE = 111.19493;

    /**
     * @return array{places: list<array{0: string, 1: string}>, place: list<int>, name: list<string>, lat: list<float>, lng: list<float>}
     */
    private static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        $path = base_path('barangays.json');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($data)) {
            throw new RuntimeException("Barangay reference file is missing or unreadable: {$path}");
        }

        $index = ['places' => [], 'place' => [], 'name' => [], 'lat' => [], 'lng' => []];

        foreach ($data as $provinces) {
            foreach ($provinces as $province => $cities) {
                // Independent and NCR cities (e.g. "City of Baguio") sit at the
                // province level with a flat barangay list and no city level of
                // their own; they are stored as both province and city.
                $byCity = array_is_list($cities) ? [$province => $cities] : $cities;

                foreach ($byCity as $city => $barangays) {
                    $placeId = count($index['places']);
                    $index['places'][] = [(string) $province, (string) $city];

                    foreach ($barangays as $barangay) {
                        $index['place'][] = $placeId;
                        $index['name'][] = $barangay['name'];
                        $index['lat'][] = (float) $barangay['lat'];
                        $index['lng'][] = (float) $barangay['lng'];
                    }
                }
            }
        }

        unset($data);

        return self::$index = $index;
    }

    /**
     * @return array{province: string, city: string, name: string, lat: float, lng: float}
     */
    private static function entry(array $index, int $i): array
    {
        [$province, $city] = $index['places'][$index['place'][$i]];

        return [
            'province' => $province,
            'city' => $city,
            'name' => $index['name'][$i],
            'lat' => $index['lat'][$i],
            'lng' => $index['lng'][$i],
        ];
    }

    /**
     * Ids of the places (province + city pairs) matching a name, case-insensitively.
     *
     * @return array<int, true>
     */
    private static function placesMatching(array $index, string $province, string $city): array
    {
        $matches = [];

        foreach ($index['places'] as $placeId => [$placeProvince, $placeCity]) {
            if (strcasecmp($placeProvince, $province) === 0 && strcasecmp($placeCity, $city) === 0) {
                $matches[$placeId] = true;
            }
        }

        return $matches;
    }

    /**
     * Cache a derived list so a picker refresh never re-reads the ~42,000-row
     * file. The key carries the file's modification time, so replacing
     * `barangays.json` invalidates every entry without a manual flush.
     *
     * @template T of array
     *
     * @param  Closure(): T  $compute
     * @return T
     */
    private static function cached(string $key, Closure $compute): array
    {
        $version = (string) @filemtime(base_path('barangays.json'));

        return Cache::rememberForever("barangay_reference:{$version}:{$key}", $compute);
    }

    /**
     * Province (or independent-city) names, alphabetical. For cascading pickers
     * that must offer the whole file, not only the places already registered.
     *
     * @return list<string>
     */
    public static function provinces(): array
    {
        return self::cached('provinces', function (): array {
            $names = array_values(array_unique(array_column(self::index()['places'], 0)));

            sort($names, SORT_NATURAL | SORT_FLAG_CASE);

            return $names;
        });
    }

    /**
     * City/municipality names of one province, alphabetical.
     *
     * @return list<string>
     */
    public static function cities(string $province): array
    {
        return self::cached('cities:'.mb_strtolower($province), function () use ($province): array {
            $names = [];

            foreach (self::index()['places'] as [$placeProvince, $placeCity]) {
                if (strcasecmp($placeProvince, $province) === 0) {
                    $names[] = $placeCity;
                }
            }

            $names = array_values(array_unique($names));
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);

            return $names;
        });
    }

    /**
     * Everything the browser needs for one province: its cities (alphabetical)
     * and each city's barangays (alphabetical), in one payload.
     *
     * @return array{cities: list<string>, barangays: array<string, list<string>>}
     */
    public static function provinceTree(string $province): array
    {
        return self::cached('tree:'.mb_strtolower($province), function () use ($province): array {
            $cities = self::cities($province);

            return [
                'cities' => $cities,
                'barangays' => array_combine($cities, array_map(fn (string $city): array => self::barangays($province, $city), $cities)),
            ];
        });
    }

    /**
     * Barangay names of one city/municipality, alphabetical.
     *
     * @return list<string>
     */
    public static function barangays(string $province, string $city): array
    {
        return self::cached('barangays:'.mb_strtolower($province).'|'.mb_strtolower($city), function () use ($province, $city): array {
            $index = self::index();
            $places = self::placesMatching($index, $province, $city);
            $names = [];

            foreach ($index['place'] as $i => $placeId) {
                if (isset($places[$placeId])) {
                    $names[] = $index['name'][$i];
                }
            }

            $names = array_values(array_unique($names));
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);

            return $names;
        });
    }

    /**
     * @return array{province: string, city: string, name: string, lat: float, lng: float}|null
     */
    public static function find(string $province, string $city, string $barangay): ?array
    {
        $index = self::index();
        $places = self::placesMatching($index, $province, $city);

        if ($places === []) {
            return null;
        }

        foreach ($index['name'] as $i => $name) {
            if (isset($places[$index['place'][$i]]) && strcasecmp($name, $barangay) === 0) {
                return self::entry($index, $i);
            }
        }

        return null;
    }

    /**
     * Nearest barangay centroid to a position, over the whole reference file.
     * Used for pins (R3.6) and live location (R2.8); the position itself is
     * never stored by the caller.
     *
     * Exact, not approximate: a candidate whose latitude alone is already
     * farther than the best distance so far cannot be nearer (a great-circle
     * distance is never shorter than the latitude gap), so it is skipped
     * without computing the full haversine.
     *
     * @return array{province: string, city: string, name: string, lat: float, lng: float}
     */
    public static function nearest(float $lat, float $lng): array
    {
        $index = self::index();
        $best = null;
        $bestDistance = INF;

        foreach ($index['lat'] as $i => $candidateLat) {
            if (abs($candidateLat - $lat) * self::KM_PER_DEGREE_LATITUDE >= $bestDistance) {
                continue;
            }

            $distance = self::distanceKm($lat, $lng, $candidateLat, $index['lng'][$i]);

            if ($distance < $bestDistance) {
                $best = $i;
                $bestDistance = $distance;
            }
        }

        return $best === null
            ? throw new RuntimeException('Barangay reference file is empty.')
            : self::entry($index, $best);
    }

    /**
     * Straight-line (haversine) distance in kilometres (R3.4).
     */
    public static function distanceKm(float $latA, float $lngA, float $latB, float $lngB): float
    {
        $dLat = deg2rad($latB - $latA);
        $dLng = deg2rad($lngB - $lngA);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($latA)) * cos(deg2rad($latB)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_KM * asin(min(1.0, sqrt($a)));
    }

    /**
     * Get or create the province/city/barangay rows for a reference entry.
     * Unique keys make a concurrent creation resolve to the existing row.
     *
     * @param  array{province: string, city: string, name: string, lat: float, lng: float}  $entry
     */
    public static function register(array $entry): BarangayRegistered
    {
        $province = ProvinceRegistered::firstOrCreate(
            ['name' => $entry['province']],
            ['created_at' => now()],
        );

        $city = CityMunicipalityRegistered::firstOrCreate(
            ['province_id' => $province->id, 'name' => $entry['city']],
            ['created_at' => now()],
        );

        return BarangayRegistered::firstOrCreate(
            ['citymunicipality_id' => $city->id, 'name' => $entry['name']],
            ['latitude' => $entry['lat'], 'longitude' => $entry['lng'], 'created_at' => now()],
        );
    }

    /**
     * Look a barangay up by name in the reference file and register it.
     */
    public static function resolve(string $province, string $city, string $barangay): BarangayRegistered
    {
        $entry = self::find($province, $city, $barangay)
            ?? throw new RuntimeException("Barangay not found in barangays.json: {$barangay}, {$city}, {$province}.");

        return self::register($entry);
    }

    /**
     * Register every barangay of one city/municipality.
     *
     * @return int number of barangays in the city
     */
    public static function registerCity(string $province, string $city): int
    {
        $index = self::index();
        $places = self::placesMatching($index, $province, $city);
        $count = 0;

        foreach ($index['place'] as $i => $placeId) {
            if (isset($places[$placeId])) {
                self::register(self::entry($index, $i));
                $count++;
            }
        }

        if ($count === 0) {
            throw new RuntimeException("City not found in barangays.json: {$city}, {$province}.");
        }

        return $count;
    }
}
