<?php

namespace App\Filament\Resources\BloodServiceFacilities\Verified;

use App\Enums\BsfKind;
use App\Models\BsfVerified;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * R3.1: a verified facility's page for an app admin to read: who it is, where, and when it is open. The editable form
 * is the Edit page; this is a read, so nothing on it looks like a field.
 */
class BsfVerifiedInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Facility')
                ->icon(Heroicon::OutlinedBuildingOffice2)
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull()
                ->schema([
                    ImageEntry::make('logo')
                        ->hiddenLabel()
                        ->state(fn (BsfVerified $record): ?string => $record->logo_url)
                        ->checkFileExistence(false)
                        ->imageHeight('4rem')
                        ->extraImgAttributes(['class' => 'object-contain'])
                        ->visible(fn (BsfVerified $record): bool => filled($record->logo_url))
                        ->columnSpanFull(),
                    TextEntry::make('bsf.full_name')->label('Full name')->weight(FontWeight::SemiBold),
                    TextEntry::make('display_name')->label('Display name')->weight(FontWeight::SemiBold),
                    TextEntry::make('kind')->badge(),
                    TextEntry::make('status')->badge(),
                ]),

            Section::make('Location')
                ->icon(Heroicon::OutlinedMapPin)
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('complete_address')->label('Address')->placeholder('—'),
                    TextEntry::make('pin')
                        ->label('Pin')
                        ->state(fn (BsfVerified $record): ?string => $record->latitude === null || $record->longitude === null
                            ? null
                            : round($record->latitude, 6).', '.round($record->longitude, 6))
                        ->url(fn (BsfVerified $record): ?string => $record->latitude === null || $record->longitude === null
                            ? null
                            : 'https://www.google.com/maps?q='.$record->latitude.','.$record->longitude, shouldOpenInNewTab: true)
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                        ->iconPosition('after')
                        ->placeholder('—'),
                ]),

            Section::make('Hours')
                ->icon(Heroicon::OutlinedClock)
                ->columns(['default' => 1, 'md' => 2])
                ->columnSpanFull()
                ->schema([
                    KeyValueEntry::make('work_days_and_hrs')
                        ->label('Operating hours')
                        ->keyLabel('Day')
                        ->valueLabel('Hours')
                        ->state(fn (BsfVerified $record): array => self::hours($record->work_days_and_hrs))
                        ->placeholder('None set'),
                    KeyValueEntry::make('donation_days_and_hrs')
                        ->label('Donation hours')
                        ->keyLabel('Day')
                        ->valueLabel('Hours')
                        ->state(fn (BsfVerified $record): array => self::hours($record->donation_days_and_hrs))
                        ->placeholder('None set')
                        // Only a blood bank records donations (R4.4, R5.3).
                        ->visible(fn (BsfVerified $record): bool => $record->kind === BsfKind::BloodBank),
                ]),

            Section::make('Record')
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull()
                ->collapsible()
                ->schema([
                    TextEntry::make('created_at')->label('Added')->dateTime('M j, Y g:i A')->placeholder('—'),
                    TextEntry::make('updated_at')->label('Last changed')->dateTime('M j, Y g:i A')->placeholder('—'),
                ]),
        ]);
    }

    /**
     * Each day with its hours as a reader says them ("8:00 AM – 5:00 PM", "24 hours"), in the order the rows are kept.
     *
     * @param  array<int, array<string, mixed>>|null  $rows
     * @return array<string, string>
     */
    public static function hours(?array $rows): array
    {
        $clock = fn (string $time): string => Carbon::parse($time, 'Asia/Manila')->format('g:i A');

        return collect($rows ?? [])
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['day'] ?? null))
            ->mapWithKeys(fn (array $row): array => [
                (string) $row['day'] => ($row['is_24h'] ?? false)
                    ? '24 hours'
                    : (filled($row['open'] ?? null) && filled($row['close'] ?? null)
                        ? $clock($row['open']).' – '.$clock($row['close']).($row['close'] < $row['open'] ? ' (next day)' : '')
                        : 'Not listed'),
            ])
            ->all();
    }
}
