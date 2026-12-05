<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified;

use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\EditBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ListBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ViewBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\RelationManagers\ContactsRelationManager;
use App\Models\BsfVerified;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class BsfVerifiedResource extends Resource
{
    protected static ?string $model = BsfVerified::class;

    protected static ?string $slug = 'blood-service-facilities/verified';

    protected static ?string $navigationLabel = 'Verified BSFs';

    protected static ?string $modelLabel = 'verified BSF';

    protected static ?string $pluralModelLabel = 'verified BSFs';

    protected static ?string $recordTitleAttribute = 'display_name';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    protected static UnitEnum|string|null $navigationGroup = 'Blood Service Facilities';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return BsfVerifiedSchema::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return BsfVerifiedInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BsfVerifiedTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBsfVerified::route('/'),
            'create' => CreateBsfVerified::route('/create'),
            'view' => ViewBsfVerified::route('/{record}'),
            'edit' => EditBsfVerified::route('/{record}/edit'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            ContactsRelationManager::class,
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('status', '!=', BsfStatus::Decommissioned)
            ->with(['bsf', 'barangay.cityMunicipality.province']);
    }
}
