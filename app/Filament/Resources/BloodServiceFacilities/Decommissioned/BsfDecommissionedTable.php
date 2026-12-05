<?php

namespace App\Filament\Resources\BloodServiceFacilities\Decommissioned;

use App\Filament\FacilityMark;
use Filament\Actions\ActionGroup;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * A row opens the facility's page, which says where its decommission stands; the menu holds the same actions as the page.
 */
class BsfDecommissionedTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('bsf.full_name')->label('Full name')->formatStateUsing(FacilityMark::cell(fn ($record) => $record, FacilityMark::MEDIUM))->searchable(),
                TextColumn::make('bsf.display_name')->label('Display name')->searchable()->sortable(),
                TextColumn::make('kind')->badge(),
                TextColumn::make('status')->badge(),
                // R3.1: where its decommission stands: under way, stopped (and can be resumed), or completed.
                TextColumn::make('latestDecommission.status')
                    ->label('Decommission')
                    ->badge()
                    ->placeholder('—'),
            ])
            ->recordUrl(fn ($record): string => BsfDecommissionedResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                ActionGroup::make(BsfDecommissionedActions::all())
                    ->label('More actions')
                    ->icon(Heroicon::EllipsisVertical)
                    ->iconButton()
                    ->color('gray')
                    ->tooltip('More actions'),
            ])
            ->defaultSort('updated_at', 'desc');
    }
}
