<?php

namespace App\Filament\Facility\Resources\TransferredUnits\Pages;

use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\RestrictedUnitTabs;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Models\BloodUnitCustodySnapshot;
use App\Services\BloodUnits\CustodyGaps;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

/**
 * R7.4: a unit this facility has handed over, as it held it. See TransferredUnitResource.
 */
class ViewTransferredUnit extends ViewRecord
{
    protected static string $resource = TransferredUnitResource::class;

    public function getTitle(): string
    {
        return 'Transferred unit';
    }

    /** @return array<int|string, string> */
    public function getBreadcrumbs(): array
    {
        return [
            'Blood Units',
            BloodUnitResource::getUrl('index', ['tab' => 'transferred']) => 'Our Units',
            $this->getRecord()->blood_id,
        ];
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
        $this->getRecord()->loadMissing('sourceBsf');

        return $schema->components([
            RestrictedUnitTabs::make(
                overviewNote: 'As this facility held it when it was handed to a courier.',
                status: TextEntry::make('status')
                    ->hiddenLabel()
                    ->badge()
                    ->state(fn (BloodUnitCustodySnapshot $record): string => BloodUnitStatus::from($record->status)->getLabel().' when it left')
                    ->color(fn (BloodUnitCustodySnapshot $record): string => BloodUnitStatus::from($record->status)->getColor())
                    ->icon(fn (BloodUnitCustodySnapshot $record): Heroicon => BloodUnitStatus::from($record->status)->getIcon()),
                custody: Section::make('Hand-over')
                    ->description('When this facility let the unit go.')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->columns(2)
                    ->schema([
                        TextEntry::make('released_at')->label('Handed over')->moment(),
                    ]),
                identifiers: [
                    // The facility's own record of the lineage, as plain text (the units it came from are not this page's to open).
                    TextEntry::make('parent_id')
                        ->label('Derived from')
                        ->copyable()
                        ->icon(Heroicon::OutlinedSquare2Stack)
                        ->iconPosition(IconPosition::After)
                        ->placeholder('Not derived from another unit'),
                ],
                screenedBy: true,
                serial: 'blood_id',
                more: [
                    Tab::make('History')
                        ->icon(Heroicon::OutlinedClock)
                        ->schema([
                            // R7.4: while the unit was away it is not this facility's to account for; say so.
                            Section::make('Out of this facility\'s custody')
                                ->description('When the unit was not this facility\'s to account for, and so is not in the timeline.')
                                ->visible(fn (BloodUnitCustodySnapshot $record): bool => app(CustodyGaps::class)->forFacility($record->blood_id, $record->bsf_verified_id) !== [])
                                ->schema([
                                    TextEntry::make('gaps')
                                        ->hiddenLabel()
                                        ->state(fn (BloodUnitCustodySnapshot $record): array => app(CustodyGaps::class)->lines($record->blood_id, $record->bsf_verified_id))
                                        ->listWithLineBreaks(),
                                ]),
                            $this->getRelationManagersContentComponent(),
                        ]),
                ],
            ),
        ]);
    }

    /** The timeline sits in the History tab, so the page is the infolist alone. */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getInfolistContentComponent(),
        ]);
    }
}
