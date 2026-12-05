<?php

namespace App\Filament\Facility\Resources\BloodUnits;

use App\Enums\AdditiveSolution;
use App\Enums\BloodComponent;
use App\Enums\ScreeningResult;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;

/**
 * R4.2.7, R7.4: the layout of the two pages that show a unit this facility does not hold, laid out as the unit's own page
 * is (the heading, then Overview, Key metadata and Screening tabs). The incoming page (a unit on its way here) and the
 * transferred page (a unit this facility handed over) share it, so they cannot drift apart, and each passes in only what
 * differs: the status badge, the custody section, and whether it names who screened the unit.
 *
 * It holds nothing about the donor, the request or the unit's own history: a page adds a History tab itself, when its
 * facility has one to show.
 */
final class RestrictedUnitTabs
{
    /** The page heading, as the unit's own page words it: blood type and component. */
    public static function heading(BloodUnit|BloodUnitCustodySnapshot $unit): string
    {
        $component = BloodComponent::tryFrom((string) $unit->component)?->getLabel() ?? (string) $unit->component;

        return self::bloodType($unit).' · '.$component;
    }

    public static function subheading(BloodUnit|BloodUnitCustodySnapshot $unit): string
    {
        return __('Expires').' '.$unit->expiration->format('M j, Y g:i A');
    }

    public static function bloodType(BloodUnit|BloodUnitCustodySnapshot $unit): string
    {
        return $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-');
    }

    /** One value as the unit's page words it: "450 mL", or "300 mL of 450 mL" once some has gone. */
    public static function volume(BloodUnit|BloodUnitCustodySnapshot $unit): string
    {
        return $unit->current_approx_volume_ml === $unit->max_approx_volume_ml
            ? $unit->current_approx_volume_ml.' mL'
            : $unit->current_approx_volume_ml.' mL of '.$unit->max_approx_volume_ml.' mL';
    }

    /**
     * @param  string  $overviewNote  what the Overview section says about whose unit this is
     * @param  TextEntry  $status  the badge in the Overview header
     * @param  Section  $custody  where the unit is, or when it left
     * @param  list<TextEntry>  $identifiers  what only this page shows in Key metadata, after the shared rows
     * @param  bool  $screenedBy  whether the Screening tab names who screened the unit
     * @param  string  $serial  the serial number's attribute: it is `serial_number` on a unit and `blood_id` on a snapshot
     * @param  list<Tab>  $more  tabs only this page has, after the shared ones
     */
    public static function make(string $overviewNote, TextEntry $status, Section $custody, array $identifiers, bool $screenedBy, string $serial, array $more = []): Tabs
    {
        return Tabs::make('Blood unit')
            ->columnSpanFull()
            ->tabs([
                self::overview($overviewNote, $status, $custody, $serial),
                self::metadata($identifiers),
                self::screening($screenedBy),
                ...$more,
            ]);
    }

    private static function overview(string $note, TextEntry $status, Section $custody, string $serial): Tab
    {
        return Tab::make('Overview')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->schema([
                Section::make('Overview')
                    ->description($note)
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->afterHeader([AliquotBadge::make(), $status])
                    ->columns(2)
                    ->schema([
                        TextEntry::make('type')
                            ->label('Blood type')
                            ->state(fn (BloodUnit|BloodUnitCustodySnapshot $record): string => self::bloodType($record)),
                        TextEntry::make('component')
                            ->label('Component')
                            ->state(fn (BloodUnit|BloodUnitCustodySnapshot $record): string => BloodComponent::tryFrom((string) $record->component)?->getLabel() ?? (string) $record->component),
                        self::copyable(TextEntry::make($serial)->label('Unit ID'))->columnSpanFull(),
                        TextEntry::make('volume')
                            ->label('Volume')
                            ->state(fn (BloodUnit|BloodUnitCustodySnapshot $record): string => self::volume($record)),
                        // A unit's own expiry notice and colour are its live state; a snapshot shows the date it had.
                        TextEntry::make('expiration')
                            ->label('Expires')
                            ->state(fn (BloodUnit|BloodUnitCustodySnapshot $record): string => $record->expiration->format('M j, Y g:i A').($record instanceof BloodUnit && $record->expiryNotice() !== null ? ' · '.$record->expiryNotice() : ''))
                            ->color(fn (BloodUnit|BloodUnitCustodySnapshot $record): ?string => $record instanceof BloodUnit ? $record->expiryColor() : null),
                        TextEntry::make('anticoagulant')
                            ->label('Anticoagulant')
                            ->state(fn (BloodUnit|BloodUnitCustodySnapshot $record): string => str_replace('_', '-', (string) $record->anticoagulant)),
                        TextEntry::make('storage_temperature')
                            ->label('Stored at')
                            ->state(fn (BloodUnit|BloodUnitCustodySnapshot $record): ?string => $record->min_temp_c === null || $record->max_temp_c === null
                                ? null
                                : $record->min_temp_c.' to '.$record->max_temp_c.' °C')
                            ->placeholder('Not recorded'),
                        TextEntry::make('additive_solution')
                            ->label('Additive solution')
                            ->state(fn (BloodUnit|BloodUnitCustodySnapshot $record): ?string => $record->additive_solution === null
                                ? null
                                : AdditiveSolution::from($record->additive_solution)->getLabel())
                            ->placeholder('Not recorded')
                            ->visible(fn (BloodUnit|BloodUnitCustodySnapshot $record): bool => (string) $record->component === BloodComponent::PackedRbc->value),
                    ]),
                $custody,
            ]);
    }

    /** @param  list<TextEntry>  $identifiers */
    private static function metadata(array $identifiers): Tab
    {
        return Tab::make('Key metadata')
            ->icon(Heroicon::OutlinedTag)
            ->schema([
                Section::make('Key metadata')
                    ->description('Identification and product information.')
                    ->icon(Heroicon::OutlinedTag)
                    ->columns(2)
                    ->schema([
                        self::copyable(TextEntry::make('external_din')->label('DIN'))->placeholder('Not recorded'),
                        self::copyable(TextEntry::make('external_product_code')->label('Product code'))->placeholder('Not recorded'),
                        TextEntry::make('sourceBsf.full_name')->label('Source facility')->placeholder('Not recorded'),
                        TextEntry::make('collection')->label('Collected')->moment(),
                        // Only for a unit that arrived with its own label (R4.2.9).
                        self::copyable(TextEntry::make('external_serial_number')->label('Outside serial number'))
                            ->columnSpanFull()
                            ->visible(fn (BloodUnit|BloodUnitCustodySnapshot $record): bool => filled($record->external_serial_number)),
                        ...$identifiers,
                    ]),
            ]);
    }

    private static function screening(bool $screenedBy): Tab
    {
        return Tab::make('Screening')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->schema([
                Section::make('Screening')
                    ->description('The donation\'s result as the facility that recorded it has it.')
                    ->columns(2)
                    ->schema([
                        Text::make('This unit has not been screened yet.')
                            ->color('gray')
                            ->columnSpanFull()
                            ->visible(fn (BloodUnit|BloodUnitCustodySnapshot $record): bool => $record->screeningResult() === null),
                        // B76: passed or failed, never the markers.
                        TextEntry::make('screening_result')
                            ->label('Result')
                            ->badge()
                            ->state(fn (BloodUnit|BloodUnitCustodySnapshot $record): ?ScreeningResult => $record->screeningResult())
                            ->visible(fn (BloodUnit|BloodUnitCustodySnapshot $record): bool => $record->screeningResult() !== null),
                        TextEntry::make('final_screened_at')
                            ->label('Screened at')
                            ->moment()
                            ->visible(fn (BloodUnit|BloodUnitCustodySnapshot $record): bool => $record->final_screened_at !== null),
                        TextEntry::make('final_screened_by')
                            ->label('Screened by')
                            ->visible(fn (BloodUnit|BloodUnitCustodySnapshot $record): bool => $screenedBy && filled($record->final_screened_by)),
                    ]),
            ]);
    }

    private static function copyable(TextEntry $entry): TextEntry
    {
        return $entry->copyable()->icon(Heroicon::OutlinedSquare2Stack)->iconPosition(IconPosition::After);
    }
}
