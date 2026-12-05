<?php

namespace App\Filament\Facility\Resources\Patients\RelationManagers;

use App\Enums\BloodUnitAction;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\UnitPageLocator;
use App\Models\BloodRequest;
use App\Models\BloodUnitTimeline;
use App\Support\ShortCode;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.2.5 (drafted, B172): the crossmatch results recorded for this patient, newest first: the unit, the result, the request it was
 * recorded against and who recorded it. A row opens the unit's page as this facility may open it now (held, on its way, or the record
 * it kept after handing the unit on), and the request's short code opens the request. Only the results this facility recorded.
 */
class PatientCrossmatchesRelationManager extends RelationManager
{
    protected static string $relationship = 'crossmatches';

    protected static ?string $title = 'Crossmatches';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->where('bsf_verified_id_at_time', Filament::getTenant()?->getKey() ?? 0)
                ->with(['recordedBy.user', 'request']))
            ->columns([
                TextColumn::make('unit')
                    ->label('Unit')
                    ->state(fn (BloodUnitTimeline $record): string => 'Unit '.ShortCode::of((string) $record->blood_id))
                    ->tooltip(fn (BloodUnitTimeline $record): string => (string) $record->blood_id),
                TextColumn::make('action')
                    ->label('Result')
                    ->badge()
                    ->state(fn (BloodUnitTimeline $record): string => $record->action === BloodUnitAction::PassedCrossmatching ? 'Compatible' : 'Incompatible')
                    ->color(fn (string $state): string => $state === 'Compatible' ? 'success' : 'danger'),
                TextColumn::make('request')
                    ->label('Request')
                    ->state(fn (BloodUnitTimeline $record): ?string => $record->request_id === null ? null : ShortCode::of((string) $record->request_id))
                    ->placeholder('—')
                    ->url(fn (BloodUnitTimeline $record): ?string => $this->requestUrl($record)),
                TextColumn::make('occured_at')->label('Recorded')->dateTime('M j, Y g:i A')->sortable(),
                TextColumn::make('recordedBy.user.name')->label('By')->placeholder('—'),
                TextColumn::make('notes')->label('Notes')->placeholder('—')->limit(40)->tooltip(fn (BloodUnitTimeline $record): ?string => $record->notes),
            ])
            ->defaultSort('occured_at', 'desc')
            ->recordUrl(fn (BloodUnitTimeline $record): ?string => app(UnitPageLocator::class)->find((string) $record->blood_id, Filament::getTenant(), Filament::auth()->user())['url'] ?? null)
            ->paginated([10, 25])
            ->emptyStateHeading('No crossmatch')
            ->emptyStateDescription('No unit has been crossmatched with this patient.');
    }

    /** The request page, when this facility may read the request (its own: it recorded the result for it). */
    private function requestUrl(BloodUnitTimeline $record): ?string
    {
        $request = $record->request;

        return $request instanceof BloodRequest && BloodRequestResource::canView($request)
            ? BloodRequestResource::getUrl('view', ['record' => $request])
            : null;
    }
}
