<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified;

use App\Enums\BsfStatus;
use App\Filament\FacilityMark;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * The list only opens a facility: clicking a row goes to its page, where an app admin edits, suspends, reactivates,
 * changes the kind of or decommissions it (BsfVerifiedActions).
 */
class BsfVerifiedTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                // B99: the facility's mark beside its name, so a list of facilities is told apart at a glance.
                TextColumn::make('bsf.full_name')->label('Full name')->formatStateUsing(FacilityMark::cell(fn ($record) => $record, FacilityMark::MEDIUM))->searchable(),
                TextColumn::make('kind')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('created_at')->label('Added')->dateTime('M j, Y')->sortable(),
            ])
            ->filters([
                // Decommissioned facilities have their own list, so only the two statuses of this one.
                SelectFilter::make('status')
                    ->options([
                        BsfStatus::Active->value => 'Active',
                        BsfStatus::Suspended->value => 'Suspended',
                    ]),
            ])
            ->recordUrl(fn ($record): string => BsfVerifiedResource::getUrl('view', ['record' => $record]))
            ->defaultSort('created_at', 'desc');
    }
}
