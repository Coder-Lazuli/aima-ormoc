<?php

namespace App\Filament\Facility\Resources\Patients\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Filament\Forms\PatientFields;
use App\Services\PatientDirectory;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

/** R5.6 (drafted, B166): the list of the facility's patients. */
class ListPatients extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;

    protected static string $resource = PatientResource::class;

    protected static ?string $title = 'Patients';

    protected ?string $subheading = 'Manage the patients your blood requests are for. Staff choose a patient when they record a request, and add one there too.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label('Add a patient')
                ->icon(Heroicon::OutlinedPlus)
                ->schema(PatientFields::make())
                ->action(function (array $data): void {
                    $staff = Filament::auth()->user()->bsfStaffAccount;

                    app(PatientDirectory::class)->add($staff->bsf_verified_id, $data, $staff, 'last_name');

                    Notification::make()->title('Added')->success()->send();
                }),
        ];
    }
}
