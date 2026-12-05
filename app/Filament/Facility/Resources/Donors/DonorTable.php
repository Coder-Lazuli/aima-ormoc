<?php

namespace App\Filament\Facility\Resources\Donors;

use App\Enums\DeferralSeverity;
use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Models\Donor;
use App\Support\DonorAvailability;
use Filament\Facades\Filament;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.4 donor directory. Blood-bank-only, network-wide, and deliberately
 * read-only: it exists so staff can find donors to contact, not to manage
 * donor accounts. R1.1 registration lives on the Register account page, R4.1
 * donation attempts on the Donation attempts page, and R2.3 profile unblocking
 * alongside the attempt whose donor is blocked.
 */
class DonorTable
{
    /** One row's reading as the viewing blood bank is allowed to see it (B75). No query: the row carries what it needs. */
    private static function availability(Donor $donor): DonorAvailability
    {
        return DonorAvailability::of(
            $donor,
            Filament::getTenant()?->getKey(),
            (bool) $donor->has_open_attempt,
            (bool) $donor->open_attempt_here,
            $donor->last_donated_at,
        );
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('profile.avatar_url')
                    ->label('')
                    ->circular()
                    ->imageSize(40),
                TextColumn::make('profile.full_name')
                    ->label('Name')
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->whereHas('profile', fn (Builder $q) => $q
                            ->where('last_name', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('middle_name', 'like', "%{$search}%")
                            ->orWhere('suffix', 'like', "%{$search}%"))),
                TextColumn::make('blood_group')
                    ->label('Blood type')
                    // The rounded tile of the other lists (resources/views/filament/hooks/type-tile.blade.php).
                    ->badge()
                    ->size(TextSize::Large)
                    ->color('gray')
                    ->state(fn (Donor $donor): ?string => $donor->bloodGroup())
                    ->placeholder('—'),
                TextColumn::make('deferral_status')
                    ->label('Availability')
                    ->badge()
                    // The same reading as the donor's page (DonorAvailability): a deferral in force first,
                    // then an attempt in progress, then a recent donation, otherwise available. What it says
                    // of a deferral or an attempt depends on whether the viewing bank holds it (B75).
                    ->state(fn (Donor $donor): DeferralSeverity|string => self::availability($donor)->state)
                    ->color(fn (mixed $state): string => DonorAvailability::colorFor($state))
                    ->description(fn (Donor $donor): ?string => self::availability($donor)->note),
                TextColumn::make('contact')
                    ->label('Contact')
                    ->state(fn (Donor $donor): array => $donor->contactLines())
                    ->formatStateUsing(fn (array $state): string => "{$state['value']}")
                    ->icon(fn (array $state): Heroicon => $state['kind']->getIcon())
                    ->iconColor(fn (array $state): string => $state['kind']->getColor())
                    ->placeholder('—')
                    ->wrap()
                    ->listWithLineBreaks(),
                TextColumn::make('distance_km')
                    ->label('Approx. distance')
                    ->state(fn (Donor $donor): ?string => $donor->distance_km === null
                        ? null
                        : number_format($donor->distance_km, 2).' km')
                    // Greyed out: no distance is worked out for a donor who is not available.
                    ->placeholder('Not available')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => DonorResource::orderNearestThenAvailable($query, $direction)),
            ])
            // Nearest first; at the same distance, available donors before the rest.
            ->defaultSort(fn (Builder $query): Builder => DonorResource::orderNearestThenAvailable($query))
            ->filters([
                SelectFilter::make('blood_group')
                    ->label('Blood type')
                    ->options(DonationStageForms::BLOOD_GROUPS)
                    ->query(function (Builder $query, array $data): Builder {
                        $group = $data['value'] ?? null;

                        if (! is_string($group) || ! preg_match('/^(AB|A|B|O)([+-])$/', $group, $found)) {
                            return $query;
                        }

                        // Donors with no blood type on record are kept: their type is not known to be a different one.
                        return $query->where(fn (Builder $match): Builder => $match
                            ->where(fn (Builder $known): Builder => $known
                                ->where('donors.blood_type', $found[1])
                                ->where('donors.rh_factor', $found[2] === '+' ? 'POSITIVE' : 'NEGATIVE'))
                            ->orWhereNull('donors.blood_type')
                            ->orWhereNull('donors.rh_factor'));
                    }),
                Filter::make('currently_available')
                    ->label('Currently available')
                    // On whenever the directory opens; staff switch it off to see everyone.
                    ->default()
                    // Available is eligible by deferral and interval (R6.3) and not in the middle of an attempt,
                    // the same rule that decides whether an attempt may be started (R4.1).
                    ->query(fn (Builder $query): Builder => $query->eligibleForAttempt()),
                SelectFilter::make('distance_km')
                    ->label('Within approx. distance')
                    ->options([
                        '5' => 'Within 5 km',
                        '10' => 'Within 10 km',
                        '20' => 'Within 20 km',
                        '50' => 'Within 50 km',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $radius = $data['value'] ?? null;

                        if (blank($radius)) {
                            return $query;
                        }

                        $facility = Filament::getTenant();

                        if ($facility === null) {
                            return $query;
                        }

                        // The expression is repeated rather than using the
                        // `distance_km` select alias: MySQL rejects select
                        // aliases in WHERE.
                        [$distance, $bindings] = DonorResource::distanceExpression($facility);
                        [$rank, $rankBindings] = DonorResource::availabilityRank();

                        // Only an available donor has a distance, so only they can be within one.
                        return $query->whereRaw("{$rank} = 0 AND {$distance} <= ?", [...$rankBindings, ...$bindings, (float) $radius]);
                    }),
            ]);
    }
}
