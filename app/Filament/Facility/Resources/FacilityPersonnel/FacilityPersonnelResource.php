<?php

namespace App\Filament\Facility\Resources\FacilityPersonnel;

use App\Enums\PersonnelKind;
use App\Filament\Facility\Resources\FacilityPersonnel\Concerns\ManagesPersonnelList;
use App\Filament\Facility\Resources\FacilityPersonnel\Pages\ListFacilityPersonnel;
use App\Filament\Facility\Resources\FacilityPersonnel\Pages\ViewFacilityPersonnel;
use App\Filament\Facility\Resources\Physicians\PhysicianResource;
use App\Models\FacilityPersonnel;
use App\Support\PeopleIcons;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;

/**
 * R3.8 (drafted, B166): the facility's list of the other personnel, everyone but its physicians, who do the steps of a donation,
 * kept by its administrators. Staff choose from it in the step forms and add a person there (ManagesPersonnelList).
 */
class FacilityPersonnelResource extends Resource
{
    use ManagesPersonnelList;

    protected static ?string $model = FacilityPersonnel::class;

    protected static ?string $tenantOwnershipRelationshipName = 'facility';

    protected static ?string $slug = 'other-personnel';

    protected static ?string $navigationLabel = 'Other Personnel';

    protected static string|\UnitEnum|null $navigationGroup = 'Other People';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'person';

    protected static ?string $pluralModelLabel = 'Other Personnel';

    /** A person with a name badge: the icon set has none, so it is drawn (see PeopleIcons). */
    public static function getNavigationIcon(): string|\BackedEnum|Htmlable|null
    {
        return PeopleIcons::personnel();
    }

    public static function kind(): PersonnelKind
    {
        return PersonnelKind::Other;
    }

    /** The page of a person on whichever list they are on. */
    public static function pageOf(FacilityPersonnel $person): string
    {
        return $person->isPhysician()
            ? PhysicianResource::getUrl('view', ['record' => $person])
            : self::getUrl('view', ['record' => $person]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFacilityPersonnel::route('/'),
            'view' => ViewFacilityPersonnel::route('/{record}'),
        ];
    }
}
