<?php

namespace App\Filament\Resources\BloodServiceFacilities\Unverified;

use App\Filament\Resources\BloodServiceFacilities\Unverified\Pages\EditUnverifiedFacility;
use App\Filament\Resources\BloodServiceFacilities\Unverified\Pages\ListUnverifiedFacilities;
use App\Models\BsfUnverified;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * R3.2 — the app administrator's view of the facilities outside the system.
 *
 * Staff register them (an app administrator has no use for one, so nothing here
 * creates one) and this is where a name a facility can no longer reach is
 * corrected: a dispute, or a mistake another facility's records now depend on.
 * A placeholder is never deleted.
 */
class UnverifiedFacilityResource extends Resource
{
    protected static ?string $model = BsfUnverified::class;

    protected static ?string $slug = 'blood-service-facilities/unverified';

    protected static ?string $navigationLabel = 'Unverified facilities';

    protected static ?string $modelLabel = 'unverified facility';

    protected static ?string $pluralModelLabel = 'unverified facilities';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentPlus;

    protected static UnitEnum|string|null $navigationGroup = 'Blood Service Facilities';

    protected static ?int $navigationSort = 2;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('bsf.display_name')->label('Name')->searchable()->sortable(),
                TextColumn::make('createdByFacility.bsf.display_name')->label('Registered by')->placeholder('Unknown'),
                TextColumn::make('created_at')->label('Registered')->day()->sortable(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->notPromoted()->with(['bsf', 'createdByFacility.bsf']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUnverifiedFacilities::route('/'),
            'edit' => EditUnverifiedFacility::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }
}
