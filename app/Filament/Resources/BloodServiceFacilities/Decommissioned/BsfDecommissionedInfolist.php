<?php

namespace App\Filament\Resources\BloodServiceFacilities\Decommissioned;

use App\Models\BsfVerified;
use App\Services\Facilities\DecommissionProgress;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * R3.1: a decommissioned facility's page: who it was, and where its decommission stands, said in words (DecommissionProgress).
 */
class BsfDecommissionedInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $progress = fn (): DecommissionProgress => app(DecommissionProgress::class);

        return $schema->components([
            Section::make('Record')
                ->icon(Heroicon::OutlinedClipboardDocumentList)
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('bsf.full_name')->label('Full name'),
                    TextEntry::make('kind')->badge(),
                    TextEntry::make('started')
                        ->label('Started')
                        ->state(fn (BsfVerified $record): ?string => $record->latestDecommission?->started_at?->format('M j, Y g:i A')
                            .($record->latestDecommission?->startedBy?->user?->profile?->full_name === null ? '' : ' by '.$record->latestDecommission->startedBy->user->profile->full_name))
                        ->placeholder('—'),
                    TextEntry::make('finished')
                        ->label('Finished')
                        ->state(fn (BsfVerified $record): ?string => $record->latestDecommission?->finished_at?->format('M j, Y g:i A'))
                        ->placeholder('Not finished'),
                    TextEntry::make('in_flight')
                        ->label('In flight when it started')
                        ->state(fn (BsfVerified $record): ?string => $progress()->inFlightWhenStarted($record->latestDecommission))
                        ->placeholder('Not recorded')
                        ->columnSpanFull(),
                ]),

            Section::make('Decommission')
                ->icon(Heroicon::OutlinedPower)
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('decommission_status')
                        ->label('Status')
                        ->state(fn (BsfVerified $record) => $record->latestDecommission?->status)
                        ->badge()
                        ->placeholder('No record'),
                    TextEntry::make('explanation')
                        ->hiddenLabel()
                        ->state(fn (BsfVerified $record): string => $progress()->explanation($record, $record->latestDecommission)),
                ]),

            Section::make('Steps')
                ->icon(Heroicon::OutlinedListBullet)
                ->description('Each is settled in this order, and only what is still unsettled is taken, so a stopped run never repeats a step.')
                ->columnSpanFull()
                ->schema([
                    KeyValueEntry::make('steps')
                        ->hiddenLabel()
                        ->keyLabel('Step')
                        ->valueLabel('Where it stands')
                        ->state(fn (BsfVerified $record): array => collect($progress()->steps($record->latestDecommission))
                            ->mapWithKeys(fn (array $step): array => [$step['label'] => trim($step['state'].($step['detail'] === '' ? '' : ': '.$step['detail']))])
                            ->all()),
                ]),
        ]);
    }
}
