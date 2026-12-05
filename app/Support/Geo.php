<?php

namespace App\Support;

/**
 * R3.4: the rules for a position on the map.
 *
 * A facility or a barangay with no pin has no coordinates, and a position
 * with one zero and one real number is not a position either. The rule lives
 * in one place so the distance, the map link and the sorting cannot disagree
 * about which facilities have a pin.
 */
final class Geo
{
    /** A usable position: both coordinates present and neither at the origin. */
    public static function hasPin(float $latitude, float $longitude): bool
    {
        return $latitude !== 0.0 && $longitude !== 0.0;
    }
}
