<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * R4.2.4: the five infectious-disease tests of a donation's screening, in the column order of
 * `blood_units`. The backing value is the column.
 */
enum ScreeningMarker: string implements HasLabel
{
    case Malaria = 'malaria';
    case SyphilisTpha = 'syphilis_tpha';
    case Hbsag = 'hbsag';
    case HivAgAb = 'hiv_ag_ab';
    case AntiHcv = 'anti_hcv';

    public function getLabel(): string
    {
        return match ($this) {
            self::Malaria => 'Malaria',
            self::SyphilisTpha => 'Syphilis (TPHA)',
            self::Hbsag => 'HBsAg',
            self::HivAgAb => 'HIV 1&2 Ag/Ab',
            self::AntiHcv => 'Anti-HCV',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->getLabel();
        }

        return $options;
    }
}
