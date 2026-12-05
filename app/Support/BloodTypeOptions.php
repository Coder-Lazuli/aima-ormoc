<?php

namespace App\Support;

use App\Actions\ProvisionScarcityThresholdsAction;

/**
 * The eight blood types as one option each, "A|POSITIVE" => "A+", for a filter or a grid row.
 */
final class BloodTypeOptions
{
    /**
     * @return array<string, string>
     */
    public static function combined(): array
    {
        $options = [];

        foreach (ProvisionScarcityThresholdsAction::BLOOD_TYPES as $type) {
            foreach (ProvisionScarcityThresholdsAction::RH_FACTORS as $rh) {
                $options["{$type}|{$rh}"] = $type.($rh === 'POSITIVE' ? '+' : '-');
            }
        }

        return $options;
    }
}
