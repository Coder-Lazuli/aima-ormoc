<?php

namespace App\Filament\Forms;

use App\Rules\GenerationalSuffix;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;

/**
 * R1.1, R3.8, R5.1 (drafted, B166): a person's name as a form asks for it, in four parts: last name, first name, middle name and a
 * generational suffix. One definition for every form that names a person (a profile, a physician, other personnel, a patient), so
 * they cannot drift apart: the same placeholders, names in capitals when the field is left, and a suffix that is Jr., Sr. or a
 * numeral, written as a Roman numeral (NameSuffix).
 */
final class PersonNameFields
{
    /**
     * @param  bool|Closure  $required  whether the last and first name are required (a Closure may take `Get $get`)
     * @return list<Component>
     */
    public static function make(bool|Closure $required = true): array
    {
        return [
            PersonNameInput::make('last_name')
                ->placeholder('SANTOS')
                ->required($required)
                ->maxLength(255),

            PersonNameInput::make('first_name')
                ->placeholder('MARIA')
                ->required($required)
                ->maxLength(255),

            // The full middle name, not an initial.
            PersonNameInput::make('middle_name')
                ->placeholder('DELA CRUZ')
                ->maxLength(100),

            TextInput::make('suffix')
                ->placeholder('Jr., III, etc.')
                // Generational suffixes only; anything else (MD, PhD, ...) is refused.
                ->rules([new GenerationalSuffix])
                // Jr. / Sr. / 3rd ... are rewritten as Roman numerals when the field is left.
                ->extraInputAttributes([
                    'x-on:blur' => 'const normalized = window.AimaNameSuffix.normalize($el.value); if (normalized !== $el.value) { $el.value = normalized; $el.dispatchEvent(new Event(\'input\')) }',
                ]),
        ];
    }
}
