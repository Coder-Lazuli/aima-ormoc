<?php

namespace App\Filament\Facility\Resources\IncomingUnits\Pages;

use App\Filament\Facility\Resources\BloodUnits\RestrictedUnitTabs;
use App\Filament\Facility\Resources\BloodUnits\UnitPageLocator;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\IncomingUnits\IncomingUnitResource;
use App\Filament\FacilityMark;
use App\Models\BloodUnit;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * R4.2.7, R7.4: a unit set aside for this facility, or on its way to it, as the facility may see it before it takes it
 * in. See IncomingUnitResource.
 */
class ViewIncomingUnit extends ViewRecord
{
    protected static string $resource = IncomingUnitResource::class;

    /** Once the unit is received, taken back or refused, a refresh goes to where it is now, not to a not found page. */
    public function mount(int|string $record): void
    {
        try {
            parent::mount($record);
        } catch (ModelNotFoundException|HttpException $exception) {
            app(UnitPageLocator::class)->followOrFail((string) $record, UnitPageLocator::INBOUND, $exception);
        }
    }

    public function getTitle(): string
    {
        return 'Incoming unit';
    }

    /** @return array<int|string, string> */
    public function getBreadcrumbs(): array
    {
        return [
            ...InboundBatchResource::crumbs(),
            $this->getRecord()->serial_number,
        ];
    }

    /** Receiving and turning units down are done on the unit's batch (R4.2.10), so this page only shows the unit. */
    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return RestrictedUnitTabs::heading($this->getRecord());
    }

    public function getSubheading(): string
    {
        return RestrictedUnitTabs::subheading($this->getRecord());
    }

    public function infolist(Schema $schema): Schema
    {
        $this->getRecord()->loadMissing(['keptBy', 'sourceBsf']);

        // The unit is still the sender's: no donor, no history, no request, no parent unit, and not who screened it (R4.2.7, R7.4).
        return $schema->components([
            RestrictedUnitTabs::make(
                overviewNote: 'The unit as the sending facility holds it. It is not this facility\'s until receipt is confirmed.',
                status: TextEntry::make('stage')
                    ->hiddenLabel()
                    ->badge()
                    ->color(fn (BloodUnit $record): string => $this->isOffered($record) ? 'info' : 'primary')
                    ->state(fn (BloodUnit $record): string => $this->isOffered($record) ? 'Ready for pickup' : 'In transit'),
                custody: Section::make('Storage')
                    ->description('Where the unit is now.')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->columns(2)
                    ->schema([
                        TextEntry::make('keptBy.display_name')->label('Held by')->formatStateUsing(FacilityMark::cell('keptBy'))->placeholder('Not recorded'),
                    ]),
                identifiers: [],
                screenedBy: false,
                serial: 'serial_number',
            ),
        ]);
    }

    private function isOffered(BloodUnit $record): bool
    {
        return $record->isOfferedTo((int) (Filament::getTenant()?->bsf_id ?? 0));
    }
}
