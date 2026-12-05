<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * R4.2.1/R4.2.2/R5.2: the four blood component values, shared by
 * `blood_units.component`, `blood_request_units.component` and
 * `bsf_scarcity_thresholds.component`.
 *
 * The column values predate this enum and are the enum's backing values, so
 * nothing about storage changes. It exists because the labels were otherwise
 * duplicated across the component selects, where they had already drifted
 * apart ("Packed RBC" on the blood unit form, "Packed red cells" on the request
 * form) with no single source to correct them from.
 *
 * The three migrations declaring the same four values as inline arrays are
 * deliberately left alone: they are historical schema definitions, and editing
 * them would not change any database that has already run them.
 */
enum BloodComponent: string implements HasLabel
{
    case WholeBlood = 'WHOLE_BLOOD';
    case PackedRbc = 'PACKED_RBC';
    case Platelets = 'PLATELETS';
    case FreshFrozenPlasma = 'FRESH_FROZEN_PLASMA';

    public function getLabel(): string
    {
        return match ($this) {
            self::WholeBlood => 'Whole blood',
            self::PackedRbc => 'Packed RBC',
            self::Platelets => 'Platelets',
            self::FreshFrozenPlasma => 'Fresh frozen plasma',
        };
    }

    /**
     * ⚠️ DRAFTED BY AGENT — NOT YET CONFIRMED (figures approved by the owner as starting values):
     * the volume in mL a unit of this component normally holds. Forms start the maximum volume
     * here; staff can still change it.
     */
    public function defaultVolumeMl(): int
    {
        return match ($this) {
            self::WholeBlood => 450,
            self::PackedRbc => 300,
            self::Platelets => 60,
            self::FreshFrozenPlasma => 250,
        };
    }

    /**
     * ⚠️ DRAFTED BY AGENT — NOT YET CONFIRMED (figures approved by the owner): the storage
     * temperature range in whole °C, [lowest, highest], that a unit of this component must be kept
     * within. A unit's own minimum and maximum may narrow it but never leave it.
     *
     * @return array{int, int}
     */
    public function storageRangeC(): array
    {
        return match ($this) {
            self::WholeBlood, self::PackedRbc => [1, 6],
            self::Platelets => [20, 24],
            self::FreshFrozenPlasma => [-30, -18],
        };
    }

    /**
     * How many days after its collection a unit of this
     * component expires. Whole blood follows the anticoagulant (CPDA-1 35 days, CPD and ACD 21; the
     * owner confirmed the figures). Packed RBC follows its additive solution (42 days, AdditiveSolution),
     * and the anticoagulant like whole blood only when it has none.
     * Platelets (5) and fresh frozen plasma (365) do not depend on it.
     */
    public function shelfLifeDays(string $anticoagulant, ?string $additiveSolution = null): int
    {
        return match ($this) {
            self::PackedRbc => AdditiveSolution::tryFrom((string) $additiveSolution)?->shelfLifeDays() ?? ($anticoagulant === 'CPDA_1' ? 35 : 21),
            self::WholeBlood => $anticoagulant === 'CPDA_1' ? 35 : 21,
            self::Platelets => 5,
            self::FreshFrozenPlasma => 365,
        };
    }

    /**
     * Option list for a Filament select.
     *
     * Deliberately an array rather than `->options(BloodComponent::class)`: the
     * class shorthand makes Filament cast the field's state to enum instances,
     * and the `in:` rules these columns are validated against cannot stringify
     * an enum. Values are returned as the plain strings the column stores.
     *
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

    /**
     * The components a whole-blood unit can be split into. WHOLE_BLOOD is
     * deliberately absent — it is the source, never a product of processing.
     *
     * @return list<string>
     */
    public static function yieldableValues(): array
    {
        return [self::PackedRbc->value, self::Platelets->value, self::FreshFrozenPlasma->value];
    }

    /**
     * The same three components as option list, for R4.2.2's processing yield.
     *
     * @return array<string, string>
     */
    public static function yieldableOptions(): array
    {
        return array_filter(
            self::options(),
            fn (string $value): bool => in_array($value, self::yieldableValues(), true),
            ARRAY_FILTER_USE_KEY,
        );
    }
}
