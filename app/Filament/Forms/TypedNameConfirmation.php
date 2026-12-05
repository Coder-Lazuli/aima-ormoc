<?php

namespace App\Filament\Forms;

use App\Models\BsfVerified;
use Closure;
use Filament\Forms\Components\TextInput;

/**
 * R3.1: the box an app admin types a facility's name into to confirm a decommission or a change of kind. Pasting and
 * dropping text are blocked, so the name is read and typed, not copied from the dialog. The server checks the name too.
 */
class TypedNameConfirmation
{
    public static function make(string $name = 'facility_name'): TextInput
    {
        return TextInput::make($name)
            ->label(fn (BsfVerified $record): string => 'Type "'.$record->display_name.'" to confirm')
            ->required()
            ->autocomplete(false)
            ->extraInputAttributes([
                'x-on:paste.prevent' => '',
                'x-on:drop.prevent' => '',
                // The browser's own context-menu paste and drag of text end up as these input types.
                'x-on:beforeinput' => "if (['insertFromPaste', 'insertFromPasteAsQuotation', 'insertFromDrop'].includes(\$event.inputType)) { \$event.preventDefault() }",
            ])
            ->rules([
                fn (BsfVerified $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                    if (! $record->confirmsName((string) $value)) {
                        $fail('Type the facility\'s name exactly to confirm.');
                    }
                },
            ]);
    }
}
