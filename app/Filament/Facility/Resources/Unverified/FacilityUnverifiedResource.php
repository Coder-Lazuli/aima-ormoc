<?php

namespace App\Filament\Facility\Resources\Unverified;

use App\Filament\Facility\Resources\Unverified\Pages\CreateUnverifiedFacility;
use App\Filament\Facility\Resources\Unverified\Pages\ListUnverifiedFacilities;
use App\Models\BsfUnverified;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FacilityUnverifiedResource extends Resource
{
    protected static ?string $model = BsfUnverified::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'unverified-facilities';

    protected static ?string $navigationLabel = 'Unverified facilities';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = 'unverified facility';

    protected static ?string $pluralModelLabel = 'unverified facilities';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentPlus;

    protected static ?int $navigationSort = 2;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->notPromoted();
    }

    public static function isRegisteredByStaff(): bool
    {
        return Filament::auth()->user()?->bsfStaffAccount !== null;
    }

    public static function canViewAny(): bool
    {
        return static::isRegisteredByStaff();
    }

    public static function canCreate(): bool
    {
        return static::isRegisteredByStaff();
    }

    public static function form(Schema $schema): Schema
    {
        return FacilityUnverifiedSchema::createForm($schema);
    }

    public static function table(Table $table): Table
    {
        return FacilityUnverifiedTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUnverifiedFacilities::route('/'),
            'create' => CreateUnverifiedFacility::route('/create'),
        ];
    }
}
