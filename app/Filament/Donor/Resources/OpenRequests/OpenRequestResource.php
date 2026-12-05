<?php

namespace App\Filament\Donor\Resources\OpenRequests;

use App\Enums\BloodRequestStatus;
use App\Enums\BsfStatus;
use App\Enums\DonorAccountStatus;
use App\Models\BloodRequest;
use App\Services\BloodRequests\DonorRequestRead;
use App\Services\BloodRequests\PublicRequestProgress;
use App\Services\BloodRequests\RequestCardCounts;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Published donor requests with approved context and aggregate progress. */
class OpenRequestResource extends Resource
{
    protected static ?string $model = BloodRequest::class;

    protected static ?string $slug = 'open-requests';

    protected static ?string $navigationLabel = 'Open requests';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'open request';

    protected static ?string $pluralModelLabel = 'open requests';

    public static function canViewAny(): bool
    {
        $user = Filament::auth()->user();

        return $user?->donorAccount?->active_status === DonorAccountStatus::Active;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function canView(Model $record): bool
    {
        if (! ($record instanceof BloodRequest) || $record->published_at === null) {
            return false;
        }

        $user = Filament::auth()->user();

        if ($user === null) {
            return false;
        }

        $donor = $user->donor()->first(['blood_type', 'rh_factor']);

        if ($donor === null || $donor->blood_type === null) {
            return true;
        }

        return $record->blood_type === $donor->blood_type
            && $record->rh_factor === $donor->rh_factor;
    }

    public static function getEloquentQuery(): Builder
    {
        // A request that has since closed stays readable by the donors it was for (the reader's own rule).
        return app(DonorRequestRead::class)->queryFor(Filament::auth()->user());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->where('status', BloodRequestStatus::Pending->value)
                // R3.1: donors are not pointed at a suspended facility's request.
                ->whereHas('fromBsfVerified', fn (Builder $facility): Builder => $facility->where('status', BsfStatus::Active))
                ->orderByDesc('is_emergency')
                ->oldest('requested_at')
                ->oldest('id'))
            ->columns([
                TextColumn::make('blood_type')
                    ->label('Blood type')
                    ->badge()
                    ->color('gray')
                    ->state(fn (BloodRequest $record): string => $record->blood_type
                        .($record->rh_factor === 'NEGATIVE' ? '−' : '+')),
                TextColumn::make('donations_needed')
                    ->label('Still needed')
                    ->state(function (BloodRequest $record): string {
                        $needed = app(PublicRequestProgress::class)->donationsNeeded(new RequestCardCounts(
                            openSlots: (int) $record->getAttribute('open_slots_count'),
                            ongoingDonations: (int) $record->getAttribute('ongoing_donations_count'),
                            readyUnits: (int) $record->getAttribute('ready_units_count'),
                        ));

                        return $needed === 1 ? '1 donation still needed' : "{$needed} donations still needed";
                    })
                    ->description(function (BloodRequest $record): string {
                        $ongoing = (int) $record->getAttribute('ongoing_donations_count');
                        $ready = (int) $record->getAttribute('ready_units_count');

                        return "{$ongoing} ongoing · {$ready} ready";
                    }),
                IconColumn::make('open')
                    ->label('')
                    ->icon(Heroicon::OutlinedChevronRight)
                    ->color('gray'),
            ])
            ->recordUrl(fn (BloodRequest $record): string => static::getUrl('view', ['record' => $record->getKey()]))
            ->emptyStateHeading('No open requests right now')
            ->emptyStateDescription('Published requests appear here as soon as a facility raises one for your blood type.')
            ->defaultPaginationPageOption(10);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOpenRequests::route('/'),
            'view' => Pages\ViewOpenRequest::route('/{record}'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return [];
    }
}
