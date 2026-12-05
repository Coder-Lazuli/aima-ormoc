<?php

namespace App\Filament\Facility\Resources\FacilityPersonnel\Pages;

use App\Enums\PersonnelKind;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\FacilityPersonnel\FacilityPersonnelResource;
use App\Filament\Forms\PersonNameFields;
use App\Services\FacilityPersonnelDirectory;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

/**
 * R3.8 (drafted, B166): the list of the facility's other personnel. The Physicians list (ListPhysicians) is this page for the
 * other kind of person.
 */
class ListFacilityPersonnel extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;

    protected static string $resource = FacilityPersonnelResource::class;

    protected static ?string $title = 'Other Personnel';

    protected ?string $subheading = 'Manage the people who perform donation steps. Staff choose them in the step forms, and add a person there too.';

    public function getHeading(): string
    {
        return (string) static::$title;
    }

    protected function getHeaderActions(): array
    {
        $kind = static::getResource()::kind();

        return [
            Action::make('add')
                ->label($kind === PersonnelKind::Physician ? 'Add a physician' : 'Add a person')
                ->icon(Heroicon::OutlinedPlus)
                ->schema(PersonNameFields::make())
                ->action(function (array $data) use ($kind): void {
                    $staff = Filament::auth()->user()->bsfStaffAccount;

                    app(FacilityPersonnelDirectory::class)->add($staff->bsf_verified_id, $data, $staff, $kind, 'last_name');

                    Notification::make()->title('Added')->success()->send();
                }),
        ];
    }
}
