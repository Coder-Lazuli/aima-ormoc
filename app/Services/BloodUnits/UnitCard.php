<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodComponent;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Support\ShortCode;

/**
 * What a unit picker shows of a unit: the card of the unit-selection step of Reserve units. The serial number a unit arrived with, the DIN and the product code are
 * in it so that a label scanned in the browser can find the unit among the cards already loaded, without asking the server.
 */
class UnitCard
{
    /** @return array<string, mixed> */
    public static function of(BloodUnit $unit): array
    {
        return [
            'serial' => (string) $unit->getKey(),
            'short' => ShortCode::of((string) $unit->getKey()),
            'type' => $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-'),
            'component' => BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component,
            'expires' => $unit->expiration?->format('M j, Y g:i A'),
            'waiting' => $unit->status !== BloodUnitStatus::Stored,
            'external' => (string) $unit->external_serial_number,
            'din' => (string) $unit->external_din,
            'product' => (string) $unit->external_product_code,
        ];
    }
}
