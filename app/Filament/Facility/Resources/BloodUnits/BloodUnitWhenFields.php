<?php

namespace App\Filament\Facility\Resources\BloodUnits;

use App\Filament\Forms\DateTimeFields;
use App\Models\BloodUnit;
use App\Support\BloodUnitEventTime;
use Filament\Forms\Components\Radio;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Js;

/**
 * "When did this happen?" for an action on a blood unit: now, or earlier (it already happened and is
 * being recorded late). The same shape as a donation attempt's step.
 *
 * Choosing "earlier" shows the time in the browser and starts it at the earliest it can be, a minute
 * after the unit's previous event (or now, if that is sooner), so staff move it forward to when it
 * happened rather than guess a time from nothing. Never in the future and never before the previous
 * event: BloodUnitEventTime refuses both on the server too.
 */
class BloodUnitWhenFields
{
    /**
     * For one unit, or for several acted on together (Issue units): the time may not be before the latest of their previous events.
     *
     * @param  BloodUnit|iterable<BloodUnit>  $units
     * @return array<Component>
     */
    public static function make(BloodUnit|iterable $units): array
    {
        $previous = collect($units instanceof BloodUnit ? [$units] : $units)
            ->map(fn (BloodUnit $unit) => BloodUnitEventTime::previous($unit)?->occured_at)
            ->filter()
            ->max();

        $earliest = $previous !== null ? $previous->copy()->startOfMinute()->addMinute() : now()->startOfMinute();

        if ($earliest->greaterThan(now())) {
            $earliest = now()->startOfMinute();
        }

        return [
            Radio::make('when')
                ->label('When did this happen?')
                ->options([
                    'now' => 'Now',
                    'earlier' => 'Earlier',
                ])
                ->default('now')
                ->inline()
                ->inlineLabel(false)
                ->afterStateUpdatedJs(
                    "if (\$state === 'earlier') { \$set('occurred_at', ".Js::from($earliest->format('Y-m-d H:i:s')).'); }'
                ),

            DateTimeFields::make('occurred_at')
                ->label('It happened at')
                ->earliest($previous?->copy()->startOfMinute())
                ->latestIsNow()
                ->help('Give the time if this already happened and is being recorded late.')
                ->required(fn (Get $get): bool => $get('when') === 'earlier')
                // Shown in the browser, with no request, and takes no row while hidden.
                ->visibleJs("\$get('when') === 'earlier'"),
        ];
    }

    /**
     * The time the form states, or null for now.
     *
     * @param  array<string, mixed>  $data
     */
    public static function stated(array $data): ?string
    {
        return ($data['when'] ?? 'now') === 'earlier' && filled($data['occurred_at'] ?? null)
            ? (string) $data['occurred_at']
            : null;
    }
}
