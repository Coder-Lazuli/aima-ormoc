<?php

namespace App\Filament\Facility\Resources\Unverified;

use App\Models\BloodServiceFacility;
use App\Support\FacilityNameKey;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class FacilityUnverifiedSchema
{
    public static function createForm(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('full_name')
                ->label('Facility name')
                ->required()
                ->maxLength(255)
                ->rules([
                    // R3.2: the same name typed differently (case, spacing,
                    // punctuation) is still the same facility, verified or not.
                    fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (BloodServiceFacility::query()->where('name_key', FacilityNameKey::for((string) $value))->exists()) {
                            $fail('A facility with this name already exists.');
                        }
                    },
                ])
                ->helperText('Registers a facility that is outside Aima Ormoc, so units and requests can refer to it. It has no staff and no access here.'),

            // Shown only after the name looked like an existing facility.
            Checkbox::make('confirmed_distinct')
                ->label('This is a different facility from the ones listed')
                ->visible(fn ($livewire): bool => (bool) ($livewire->suspectedDuplicate ?? false)),
        ]);
    }
}
