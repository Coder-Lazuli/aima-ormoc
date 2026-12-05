<?php

namespace App\Filament\Forms\Components;

use App\Enums\BloodComponent;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;

/**
 * R4.1/R5.2: what an unverified facility's paper request asks for, as a switch for each of the four blood components. Whole blood
 * is either wanted alone or not at all, so switching it on switches the components off and switching a component on
 * switches it off; one is always on, so the last one cannot be switched off. The browser keeps them so with no request,
 * and the server checks the choice again (`DonationTargetService::assertWantedComponents`).
 */
final class ComponentChoice
{
    /** What the switches hold before anything is changed: whole blood. */
    public const DEFAULT = [
        BloodComponent::WholeBlood->value => true,
        BloodComponent::PackedRbc->value => false,
        BloodComponent::Platelets->value => false,
        BloodComponent::FreshFrozenPlasma->value => false,
    ];

    public static function make(string $name, string $label): Fieldset
    {
        return Fieldset::make($label)
            ->columns(2)
            ->schema(collect(BloodComponent::cases())->map(
                fn (BloodComponent $component): Toggle => Toggle::make($name.'.'.$component->value)
                    ->label($component->getLabel())
                    ->default($component === BloodComponent::WholeBlood)
                    ->afterStateUpdatedJs(self::keepOneChoice($name, $component)),
            )->all());
    }

    /** Whole blood against the components, and never none, on the switch just changed. */
    private static function keepOneChoice(string $name, BloodComponent $changed): string
    {
        $whole = BloodComponent::WholeBlood->value;
        $components = json_encode(BloodComponent::yieldableValues());
        $key = $changed->value;

        return <<<JS
            const whole = '{$whole}';
            const components = {$components};
            const group = '{$name}';
            const on = (key) => !! \$get(group + '.' + key);

            if ('{$key}' === whole) {
                if (\$state) {
                    components.forEach((key) => \$set(group + '.' + key, false));
                } else if (! components.some(on)) {
                    \$set(group + '.' + whole, true);
                }
            } else if (\$state) {
                \$set(group + '.' + whole, false);
            } else if (! components.some(on) && ! on(whole)) {
                \$set(group + '.' + whole, true);
            }
            JS;
    }
}
