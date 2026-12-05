<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * B33/R4.2.2/R4.2.9: the solution a packed RBC unit is kept in, which sets how long it lasts.
 *
 * `None` is a real answer for packed RBC (the red cells are kept in the anticoagulant alone); the
 * column is empty only for the other components.
 */
enum AdditiveSolution: string implements HasLabel
{
    case None = 'NONE';
    case Sagm = 'SAGM';
    case As1 = 'AS_1';
    case As3 = 'AS_3';
    case As5 = 'AS_5';

    public function getLabel(): string
    {
        return match ($this) {
            self::Sagm => 'SAGM',
            self::As1 => 'AS-1',
            self::As3 => 'AS-3',
            self::As5 => 'AS-5',
            self::None => 'None',
        };
    }

    /**
     * ⚠️ DRAFTED BY AGENT — NOT YET CONFIRMED (figures approved by the owner): the days after
     * collection that red cells in this additive keep, or null for None, where the anticoagulant
     * decides (see BloodComponent::shelfLifeDays()). The 42 days is the international figure; the
     * Philippine clinical practice guideline quotes it "with the appropriate additives", and the DOH
     * Manual of Standards could not be found online to confirm it.
     */
    public function shelfLifeDays(): ?int
    {
        return $this === self::None ? null : 42;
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
