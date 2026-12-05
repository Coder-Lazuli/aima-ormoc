<?php

namespace App\Filament\Facility\Resources\Physicians;

use App\Enums\PersonnelKind;
use App\Filament\Facility\Resources\FacilityPersonnel\Concerns\ManagesPersonnelList;
use App\Filament\Facility\Resources\Physicians\Pages\ListPhysicians;
use App\Filament\Facility\Resources\Physicians\Pages\ViewPhysician;
use App\Filament\Facility\Resources\Physicians\RelationManagers\PhysicianRequestsRelationManager;
use App\Models\FacilityPersonnel;
use App\Support\PeopleIcons;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;

/**
 * R3.8, R5.1 (drafted, B166): the facility's list of its physicians, the people a blood request names as having ordered it, kept by
 * its administrators. Staff choose from it on the request form and add a physician there (ManagesPersonnelList). A physician who
 * also does a step of a donation is chosen for it from the same list as everyone.
 */
class PhysicianResource extends Resource
{
    use ManagesPersonnelList;

    protected static ?string $model = FacilityPersonnel::class;

    protected static ?string $tenantOwnershipRelationshipName = 'facility';

    protected static ?string $slug = 'physicians';

    protected static ?string $navigationLabel = 'Physicians';

    protected static string|\UnitEnum|null $navigationGroup = 'Other People';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'physician';

    protected static ?string $pluralModelLabel = 'Physicians';

    /** A person with a medical cross: the icon set has none, so it is drawn (see PeopleIcons). */
    public static function getNavigationIcon(): string|\BackedEnum|Htmlable|null
    {
        return PeopleIcons::physician();
    }

    public static function kind(): PersonnelKind
    {
        return PersonnelKind::Physician;
    }

    public static function getRelations(): array
    {
        return [PhysicianRequestsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPhysicians::route('/'),
            'view' => ViewPhysician::route('/{record}'),
        ];
    }
}
