<?php

namespace App\Filament\Forms;

use App\Support\BarangayReference;
use App\Support\DonorAge;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Component;

/**
 * The details of a person's profile, as entered at a desk: name, suffix, sex,
 * birthdate and address.
 *
 * One definition used by every form that creates a profile (the register
 * account wizard, adding a walk-in donor), so they cannot drift apart: the same
 * placeholders, the same suffix normaliser, Male by default, the youngest
 * allowed birthdate, and the same province, city and barangay picker with Ormoc
 * City preselected. A form only decides what is required and how a duplicate
 * identity is recognised, since that depends on what it creates.
 */
final class ProfileDetails
{
    /** Latest birthdate of someone who is 16 today: nobody younger is registered. */
    public static function youngestBirthdate(): string
    {
        return DonorAge::latestBirthdate()->toDateString();
    }

    /**
     * The form's starting state. `form->fill([...])` replaces every field's own
     * default, so each default has to be listed here, not only on the field.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'sex' => 'MALE',
            'birthdate' => self::youngestBirthdate(),
            'location' => [
                'province' => 'Leyte',
                'city' => 'Ormoc City',
                'barangay' => BarangayReference::barangays('Leyte', 'Ormoc City')[0] ?? null,
            ],
        ];
    }

    /**
     * @param  bool|Closure  $required  whether name, sex, birthdate and address are required (a Closure may take `Get $get`)
     * @param  Closure  $seed  returns the province data shipped with the page, so the current province needs no fetch
     * @param  Closure|null  $birthdateRule  `fn (Get $get): Closure` returning a validation rule that recognises a duplicate identity
     * @param  bool  $donating  the person is being recorded as a donor, so the birthdate is also held to the oldest age to donate (R4.1)
     * @return list<Component>
     */
    public static function fields(bool|Closure $required, Closure $seed, ?Closure $birthdateRule = null, bool $donating = false): array
    {
        return [
            // The four parts of the name, as every form that names a person asks for them (PersonNameFields).
            ...PersonNameFields::make($required),

            Select::make('sex')
                ->selectablePlaceholder(false)
                ->options([
                    'MALE' => 'Male',
                    'FEMALE' => 'Female',
                ])
                ->required($required),

            DatePicker::make('birthdate')
                // Written out (7 Nov 1999) so day and month cannot be misread.
                ->native(false)
                // Choosing a day is the whole interaction: close the calendar.
                ->closeOnDateSelection()
                ->displayFormat('j M Y')
                // Stored as a plain date, whatever the picker shows.
                ->format('Y-m-d')
                // End of that day: the picker's value can carry a time of day, which
                // would otherwise fail a limit set at midnight.
                ->maxDate(fn () => DonorAge::latestBirthdate())
                // R4.1: someone past 65 is not recorded as a new donor. Registering a user has no upper age (R1.16).
                ->when($donating, fn (DatePicker $field): DatePicker => $field->minDate(fn () => DonorAge::earliestBirthdate()))
                ->required($required)
                ->when($birthdateRule !== null, fn (DatePicker $field): DatePicker => $field->rule($birthdateRule)),

            ViewField::make('location')
                ->view('filament.forms.address-cascade')
                ->viewData(fn (): array => [
                    'provinces' => BarangayReference::provinces(),
                    // The current province ships with the page; every other one is
                    // fetched on first use and then kept by the browser.
                    'seed' => $seed(),
                ])
                ->columnSpanFull()
                ->required($required)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    $place = is_array($value) ? $value : [];

                    if (BarangayReference::find((string) ($place['province'] ?? ''), (string) ($place['city'] ?? ''), (string) ($place['barangay'] ?? '')) === null) {
                        $fail('Choose a valid province, city/municipality and barangay.');
                    }
                }),
        ];
    }
}
