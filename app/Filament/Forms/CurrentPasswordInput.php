<?php

namespace App\Filament\Forms;

use App\Services\Auth\CurrentPasswordCheck;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;

/**
 * The current-password field of a confirmation modal. Checked against the signed-in panel's own guard, and failed
 * guesses are counted per person and per action (five a minute), across reopenings of the modal.
 */
class CurrentPasswordInput
{
    public static function make(string $limiterPrefix): TextInput
    {
        return TextInput::make('current_password')
            ->label('Current password')
            ->password()
            ->autocomplete('current-password')
            ->required()
            ->rules(['bail', 'string'])
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($limiterPrefix): void {
                $reason = app(CurrentPasswordCheck::class)->failure(Filament::auth()->user(), $value, $limiterPrefix);

                if ($reason !== null) {
                    $fail($reason);
                }
            });
    }
}
