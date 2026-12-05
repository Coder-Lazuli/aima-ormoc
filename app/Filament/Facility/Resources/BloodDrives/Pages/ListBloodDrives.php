<?php

namespace App\Filament\Facility\Resources\BloodDrives\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveTabs;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * R5.3 — the drive list.
 *
 * The create button's visibility is left to `CreateAction`'s own authorization,
 * which reaches `BloodDriveResource::canCreate()` and therefore
 * `BloodDrivePolicy::create()`. That gate is an ADMINISTRATOR at the host
 * (R5.3-EX2), and restating it in the page would give the rule two homes that
 * could disagree.
 */
class ListBloodDrives extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;

    protected static string $resource = BloodDriveResource::class;

    protected static ?string $title = 'Blood drives';

    protected ?string $subheading = 'Drives your facility hosts, plus any you have been invited to partner on.';

    public function getHeading(): string
    {
        return 'Blood drives';
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return BloodDriveTabs::forFacility();
    }

    /** Opens on the drives still to come, where staff plan. */
    public function getDefaultActiveTab(): string|int|null
    {
        return BloodDriveTabs::DEFAULT;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
