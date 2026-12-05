<?php

namespace Database\Factories;

use App\Models\BarangayRegistered;
use App\Models\CityMunicipalityRegistered;
use App\Models\ProvinceRegistered;

/**
 * The registered-location chain that `profiles.barangay_id` and
 * `bsf_verified.barangay_id` need. The migrations create these three tables but
 * populate none of them, and `provinces_registered.name` is unique, so this has
 * to be get-or-create rather than a plain factory: calling it twice must return
 * the same rows instead of colliding.
 *
 * It lives beside the project factories rather than in tests/Support because
 * those factories need it too, and a factory should not reach into the test
 * namespace.
 */
final class RegisteredLocation
{
    public static function provinceId(): int
    {
        return ProvinceRegistered::firstOrCreate(
            ['name' => 'Leyte'],
            ['created_at' => now()],
        )->id;
    }

    public static function cityId(): int
    {
        return CityMunicipalityRegistered::firstOrCreate(
            ['province_id' => self::provinceId(), 'name' => 'Ormoc City'],
            ['created_at' => now()],
        )->id;
    }

    public static function barangayId(): int
    {
        return BarangayRegistered::firstOrCreate(
            ['citymunicipality_id' => self::cityId(), 'name' => 'Test Barangay'],
            ['latitude' => 11.0042, 'longitude' => 124.6113, 'created_at' => now()],
        )->id;
    }
}
