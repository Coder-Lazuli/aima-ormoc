<?php

namespace App\Filament\Forms;

use App\Support\PersonName;
use Filament\Forms\Components\TextInput;

/**
 * R1.1, R3.8, R5.1 (drafted, B153): a text input for a person's name, written in capitals when the field is left
 * (`public/js/app/name-case.js`) and again when the form is submitted, as the server does whatever the browser did.
 */
final class PersonNameInput
{
    public static function on(TextInput $field): TextInput
    {
        return $field
            ->extraInputAttributes([
                'x-on:blur' => 'const upper = window.AimaNameCase.upper($el.value); if (upper !== $el.value) { $el.value = upper; $el.dispatchEvent(new Event(\'input\')) }',
            ])
            ->dehydrateStateUsing(fn (?string $state): ?string => PersonName::normalize($state));
    }

    public static function make(string $name): TextInput
    {
        return self::on(TextInput::make($name));
    }
}
