<?php

namespace App\Support;

/**
 * R3.4 — the haversine expression for the database, where the donor directory
 * has to filter and sort on distance across a paginated list. Display-only
 * distances use BarangayReference::distanceKm() in PHP; both use the same
 * Earth radius so they agree.
 */
final class GeoSql
{
    private const EARTH_RADIUS_KM = 6371.0088;

    /**
     * SQL for the straight-line distance in km between two columns and a fixed
     * point, plus its bindings in placeholder order. The fixed point is bound,
     * never interpolated.
     *
     * @return array{0: string, 1: list<float>}
     */
    public static function distanceKm(string $latColumn, string $lngColumn, float $lat, float $lng): array
    {
        $sql = '('.self::EARTH_RADIUS_KM.' * 2 * ASIN(LEAST(1, SQRT('
            ."POW(SIN(RADIANS({$latColumn} - ?) / 2), 2)"
            ." + COS(RADIANS(?)) * COS(RADIANS({$latColumn}))"
            ." * POW(SIN(RADIANS({$lngColumn} - ?) / 2), 2)"
            .'))))';

        return [$sql, [$lat, $lat, $lng]];
    }
}
