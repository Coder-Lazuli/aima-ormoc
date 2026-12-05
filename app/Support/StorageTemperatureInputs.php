<?php

namespace App\Support;

use App\Enums\BloodComponent;

/**
 * The attributes a unit's minimum and maximum storage temperature box carries so the browser can
 * tell staff, as they leave it, that it is outside the component's storage range or the wrong way
 * round (see public/js/app/vitals-validate.js). The server checks again when the form is sent.
 */
class StorageTemperatureInputs
{
    /**
     * @param  'min_temp_c'|'max_temp_c'  $field
     * @param  BloodComponent|null  $fixed  the component when there is only one; null reads the form's own component select
     * @param  string  $line  the number of a form line when the boxes repeat (Record processing), so each line's boxes and component select are named with it
     * @return array<string, string>
     */
    public static function attributes(string $field, ?BloodComponent $fixed = null, bool $advisory = false, string $line = ''): array
    {
        $suffix = $line === '' ? '' : '_'.$line;
        $isMin = $field === 'min_temp_c';
        $word = $isMin ? 'minimum' : 'maximum';

        $limits = $fixed === null
            ? [
                // Written without quotes (COMPONENT:lowest:highest, comma between): a quote inside an
                // attribute value ends the attribute in the page.
                'data-vital-by-component' => collect(BloodComponent::cases())
                    ->map(fn (BloodComponent $component): string => $component->value.':'.implode(':', $component->storageRangeC()))
                    ->implode(','),
                'data-vital-component-field' => 'component'.$suffix,
                'data-vital-message' => "The {$word} temperature must be a whole number from {min} to {max} °C for this component.",
            ]
            : [
                'data-vital-min' => (string) $fixed->storageRangeC()[0],
                'data-vital-max' => (string) $fixed->storageRangeC()[1],
                'data-vital-message' => sprintf(
                    'The %s temperature must be a whole number from %d to %d °C.',
                    $word,
                    ...$fixed->storageRangeC(),
                ),
            ];

        if ($advisory) {
            // The range is a guide: outside it is a warning, and only a fraction or the wrong order is an error.
            $limits['data-vital-advisory'] = '1';
            $limits['data-vital-warning-message'] = 'Outside the recommended {min} to {max} °C for this component.';
            $limits['data-vital-message'] = "The {$word} temperature must be a whole number.";
        }

        return [
            'data-vital' => '1',
            'data-vital-integer' => '1',
            ...$limits,
            ($isMin ? 'data-vital-at-most' : 'data-vital-at-least') => ($isMin ? 'max_temp_c' : 'min_temp_c').$suffix,
            'data-vital-order-message' => $isMin
                ? 'The minimum temperature cannot be above the maximum.'
                : 'The maximum temperature cannot be below the minimum.',
        ];
    }
}
