<?php

namespace App\Services\Geocoding;

use RuntimeException;

/**
 * The address search could not be completed right now (rate limited by us or by
 * the provider, or the provider is down). Never blocks saving: staff can still
 * place the pin and type the address by hand (R3.6).
 */
class GeocodingUnavailableException extends RuntimeException {}
