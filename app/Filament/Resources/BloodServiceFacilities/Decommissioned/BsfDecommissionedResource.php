<?php

namespace App\Filament\Resources\BloodServiceFacilities\Decommissioned;

use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\Pages\ListBsfDecommissioned;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\Pages\ViewBsfDecommissioned;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedSchema;
use App\Models\BsfVerified;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class BsfDecommissionedResource extends Resource
{
    protected static ?string $model = BsfVerified::class;

    protected static ?string $slug = 'blood-service-facilities/decommissioned';

    protected static ?string $navigationLabel = 'Decommissioned BSFs';

    protected static ?string $modelLabel = 'decommissioned BSF';

    protected static ?string $pluralModelLabel = 'decommissioned BSFs';

    protected static ?string $recordTitleAttribute = 'display_name';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedPower;

    protected static UnitEnum|string|null $navigationGroup = 'Blood Service Facilities';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return BsfVerifiedSchema::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return BsfDecommissionedInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BsfDecommissionedTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBsfDecommissioned::route('/'),
            'view' => ViewBsfDecommissioned::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('status', BsfStatus::Decommissioned)
            ->with(['bsf', 'latestDecommission.startedBy.user.profile']);
    }
}
