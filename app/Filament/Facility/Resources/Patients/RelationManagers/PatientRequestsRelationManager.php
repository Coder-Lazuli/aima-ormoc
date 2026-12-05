<?php

namespace App\Filament\Facility\Resources\Patients\RelationManagers;

use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Models\BloodRequest;
use App\Support\ShortCode;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** R5.6 (drafted, B166): the requests that name this patient, newest first, each opening the request. */
class PatientRequestsRelationManager extends RelationManager
{
    protected static string $relationship = 'requests';

    protected static ?string $title = 'Requests';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label('Request')
                    ->state(fn (BloodRequest $record): string => ShortCode::of((string) $record->getKey()))
                    ->tooltip(fn (BloodRequest $record): string => (string) $record->getKey()),
                TextColumn::make('blood_type')
                    ->label('Blood type')
                    ->state(fn (BloodRequest $record): string => BloodRequestDisplay::bloodType($record)),
                TextColumn::make('status')->label('Status')->badge(),
                TextColumn::make('requested_at')->label('Requested')->dateTime('M j, Y g:i A')->sortable(),
            ])
            ->defaultSort('requested_at', 'desc')
            ->recordUrl(fn (BloodRequest $record): string => BloodRequestResource::getUrl('view', ['record' => $record]))
            ->paginated([10, 25])
            ->emptyStateHeading('No request')
            ->emptyStateDescription('No request of this facility names this patient.');
    }
}
