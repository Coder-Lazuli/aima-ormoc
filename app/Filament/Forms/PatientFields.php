<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;

/**
 * R5.6 (drafted, B166): a patient as a form asks for them: the four name parts (PersonNameFields), the sex and the birthdate, which
 * together tell two patients of one name apart. One definition for the Add window of the picker, the Add a patient window of the list
 * and the Edit window, so they cannot drift apart.
 *
 * The birthdate is required and starts on today (the picker's own latest date, so it opens on the date the calendar shows); it cannot
 * be in the future. The Edit window fills it from the patient.
 */
final class PatientFields
{
    /** @return list<Component> */
    public static function make(): array
    {
        return [
            ...PersonNameFields::make(),

            Select::make('sex')
                ->label('Sex')
                ->options(['MALE' => 'Male', 'FEMALE' => 'Female'])
                ->default('MALE')
                ->selectablePlaceholder(false)
                ->required(),

            DatePicker::make('birthdate')
                ->label('Birthdate')
                // Written out (7 Nov 1999) so day and month cannot be misread.
                ->native(false)
                ->closeOnDateSelection()
                ->displayFormat('j M Y')
                // Stored as a plain date, whatever the picker shows.
                ->format('Y-m-d')
                ->default(fn (): string => now()->toDateString())
                ->maxDate(fn () => now()->endOfDay())
                ->required(),
        ];
    }
}
