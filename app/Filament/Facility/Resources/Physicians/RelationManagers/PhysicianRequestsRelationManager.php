<?php

namespace App\Filament\Facility\Resources\Physicians\RelationManagers;

use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Models\BloodRequest;
use App\Support\ShortCode;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * R3.8, R5.1 (drafted, B166): the requests this physician is named on as having ordered them, newest first, each opening the request.
 * They are the facility's own requests, so the patient's name is shown here as it is on the request's page (R7.4).
 */
class PhysicianRequestsRelationManager extends RelationManager
{
    protected static string $relationship = 'physicianRequests';

    protected static ?string $title = 'Requests';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label('Request')
                    ->state(fn (BloodRequest $record): string => ShortCode::of((string) $record->getKey()))
                    ->tooltip(fn (BloodRequest $record): string => (string) $record->getKey()),
                TextColumn::make('patient_name')->label('Patient')->placeholder('—'),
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
            ->emptyStateDescription('No request names this physician.');
    }
}
