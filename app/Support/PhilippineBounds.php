<?php

namespace App\Support;

/**
 * R3.6 — the bounding box a facility or venue pin must fall inside. Generous on
 * purpose: it exists to reject typos and swapped coordinates, not to police
 * the coastline. The exact box is an open item for the project owner.
 */
final class PhilippineBounds
{
    public const MIN_LATITUDE = 4.5;

    public const MAX_LATITUDE = 21.5;

    public const MIN_LONGITUDE = 116.0;

    public const MAX_LONGITUDE = 127.0;

    public static function contains(float $latitude, float $longitude): bool
    {
        return $latitude >= self::MIN_LATITUDE && $latitude <= self::MAX_LATITUDE
            && $longitude >= self::MIN_LONGITUDE && $longitude <= self::MAX_LONGITUDE;
    }
}
