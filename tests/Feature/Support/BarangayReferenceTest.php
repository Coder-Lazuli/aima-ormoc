<?php

use App\Models\BarangayRegistered;
use App\Models\CityMunicipalityRegistered;
use App\Models\ProvinceRegistered;
use App\Support\BarangayReference;

/*
 * R2.8 / R3.4 — the barangay reference file service. The nearest-barangay
 * lookup skips candidates by latitude gap for speed; these tests compare it
 * against an independent brute-force scan so that shortcut stays exact.
 */

/**
 * Every barangay in the file, decoded independently of the service under test.
 *
 * @return list<array{province: string, city: string, name: string, lat: float, lng: float}>
 */
function referenceBruteForce(): array
{
    $data = json_decode((string) file_get_contents(base_path('barangays.json')), true);
    $all = [];

    foreach ($data as $provinces) {
        foreach ($provinces as $province => $cities) {
            $byCity = array_is_list($cities) ? [$province => $cities] : $cities;

            foreach ($byCity as $city => $barangays) {
                foreach ($barangays as $b) {
                    $all[] = ['province' => $province, 'city' => $city, 'name' => $b['name'], 'lat' => (float) $b['lat'], 'lng' => (float) $b['lng']];
                }
            }
        }
    }

    return $all;
}

it('finds the nearest barangay exactly, matching a brute-force scan (R2.8)', function (): void {
    $all = referenceBruteForce();
    mt_srand(20261003);

    // Random points across the whole country, in the sea and on land, plus the
    // five pilot facilities.
    $points = [[11.004237, 124.61129], [11.004068, 124.614482], [11.011098, 124.609543], [11.02262, 124.60315], [11.004991, 124.61181]];
    for ($i = 0; $i < 60; $i++) {
        $points[] = [4.6 + mt_rand() / mt_getrandmax() * 16.8, 116.1 + mt_rand() / mt_getrandmax() * 10.8];
    }

    foreach ($points as [$lat, $lng]) {
        $expected = null;
        $best = INF;
        foreach ($all as $candidate) {
            $d = BarangayReference::distanceKm($lat, $lng, $candidate['lat'], $candidate['lng']);
            if ($d < $best) {
                $best = $d;
                $expected = $candidate;
            }
        }

        expect(BarangayReference::nearest($lat, $lng))->toBe($expected);
    }
});

it('snaps the five pilot facilities to the expected Ormoc barangays (R3.6)', function (): void {
    expect(BarangayReference::nearest(11.004237, 124.61129)['name'])->toBe('Barangay South')
        ->and(BarangayReference::nearest(11.004068, 124.614482)['name'])->toBe('Can-adieng')
        ->and(BarangayReference::nearest(11.011098, 124.609543)['name'])->toBe('Barangay West')
        ->and(BarangayReference::nearest(11.02262, 124.60315)['name'])->toBe('Cogon Combado');
});

it('finds a barangay by name, case-insensitively, and returns null when it is absent (R2.8)', function (): void {
    expect(BarangayReference::find('leyte', 'ormoc city', 'COGON COMBADO'))
        ->toMatchArray(['province' => 'Leyte', 'city' => 'Ormoc City', 'name' => 'Cogon Combado'])
        ->and(BarangayReference::find('Leyte', 'Ormoc City', 'Cogon'))->toBeNull()
        ->and(BarangayReference::find('Leyte', 'Nowhere City', 'Cogon Combado'))->toBeNull();
});

it('treats an independent city listed at the province level as both province and city (R2.8)', function (): void {
    $entry = BarangayReference::find('City of Baguio', 'City of Baguio', 'Mines View Park');

    expect($entry)->not->toBeNull()
        ->and($entry['province'])->toBe('City of Baguio')
        ->and($entry['city'])->toBe('City of Baguio');
});

it('registers the whole of Ormoc City, once, however often it is run (R2.8)', function (): void {
    expect(BarangayReference::registerCity('Leyte', 'Ormoc City'))->toBe(85);
    BarangayReference::registerCity('Leyte', 'Ormoc City');

    expect(ProvinceRegistered::query()->where('name', 'Leyte')->count())->toBe(1)
        ->and(CityMunicipalityRegistered::query()->where('name', 'Ormoc City')->count())->toBe(1)
        ->and(BarangayRegistered::query()->count())->toBe(85);
});

it('registers a barangay on demand with its coordinates and reuses it afterwards (R2.8)', function (): void {
    $first = BarangayReference::resolve('Leyte', 'Ormoc City', 'Cogon Combado');
    $second = BarangayReference::resolve('leyte', 'ormoc city', 'cogon combado');

    expect($second->id)->toBe($first->id)
        ->and($first->latitude)->toBeFloat()
        ->and($first->longitude)->toBeFloat()
        ->and(BarangayRegistered::query()->count())->toBe(1);
});

it('reports a clear error for a place that is not in the reference file (R2.8)', function (): void {
    expect(fn () => BarangayReference::resolve('Leyte', 'Ormoc City', 'Atlantis'))->toThrow(RuntimeException::class, 'not found');
    expect(fn () => BarangayReference::registerCity('Leyte', 'Atlantis'))->toThrow(RuntimeException::class, 'not found');
});

it('computes straight-line distance with the haversine formula (R3.4)', function (): void {
    // One degree of latitude is about 111.2 km; the same point is zero.
    expect(BarangayReference::distanceKm(11.0, 124.6, 12.0, 124.6))->toEqualWithDelta(111.2, 0.1)
        ->and(BarangayReference::distanceKm(11.0, 124.6, 11.0, 124.6))->toBe(0.0);
});
