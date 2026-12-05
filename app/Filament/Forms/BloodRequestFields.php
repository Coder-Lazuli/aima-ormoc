<?php

namespace App\Filament\Forms;

use App\Enums\PersonnelKind;
use App\Support\BloodTypeOptions;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;

/**
 * R5.1: the fields a blood request's form shares when it is recorded and when it is edited.
 */
final class BloodRequestFields
{
    public static function emergency(): Toggle
    {
        return Toggle::make('is_emergency')
            ->label('Emergency')
            ->helperText('Presentation and prioritization only. This changes no part of how the request is matched or filled, and it fires no additional notification.')
            ->default(false);
    }

    /** A physician of the facility's list, chosen or added there (R3.8). */
    public static function physician(int $bsfVerifiedId): Select
    {
        return PersonnelSelect::make('physician', $bsfVerifiedId, PersonnelKind::Physician)
            ->label('Physician')
            ->required();
    }

    /** One choice, type and Rh together, in the notation of a bag label; it starts on the first. */
    public static function bloodType(): Select
    {
        return Select::make('blood_type')
            ->label('Blood type')
            ->options(BloodTypeOptions::combined())
            ->default(array_key_first(BloodTypeOptions::combined()))
            ->selectablePlaceholder(false)
            ->native();
    }
}
