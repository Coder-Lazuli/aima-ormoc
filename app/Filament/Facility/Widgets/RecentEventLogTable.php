<?php

namespace App\Filament\Facility\Widgets;

use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\UnitPageLocator;
use App\Filament\Facility\Resources\DomainLogs\DomainLogLinks;
use App\Filament\Facility\Resources\DomainLogs\DomainLogResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Models\DomainLog;
use App\Services\DomainLogs\DomainLogQuery;
use App\Support\DomainLogSource;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * R7.5: the latest entries of the facility's event log, for its administrators, who are the only ones who may read it.
 */
class RecentEventLogTable extends TableWidget
{
    protected static bool $isLazy = false;

    /** How many entries the table shows. */
    private const ROWS = 5;

    protected static ?int $sort = 12;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Recent activity')
            ->poll('30s.visible')
            // The newest few of each source, then the newest of those: the whole history is never built and sorted.
            ->query(DomainLog::query()
                ->fromSub(DomainLogQuery::unionFor(Filament::getTenant()?->getKey(), self::ROWS), 'domain_logs')
                ->orderByDesc('occured_at')
                ->limit(self::ROWS))
            ->columns([
                TextColumn::make('occured_at')->label('Occurred')->moment(),
                TextColumn::make('source')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state): string => DomainLogSource::tryFrom($state)?->getLabel() ?? $state),
                TextColumn::make('action')->badge()->state(fn (DomainLog $record): string => $record->actionLabel()),
                TextColumn::make('subject')->state(fn (DomainLog $record): string => $record->subjectLabel()),
                TextColumn::make('correction')->badge()->state(fn (DomainLog $record): ?string => $record->correctionLabel()),
                TextColumn::make('description')->placeholder('—')->limit(60),
            ])
            ->paginated(false)
            ->recordUrl(fn (DomainLog $record): ?string => $this->subjectUrl($record))
            ->headerActions([
                Action::make('seeMore')
                    ->label('See more')
                    ->icon(Heroicon::ChevronRight)
                    ->iconPosition(IconPosition::After)
                    ->color('gray')
                    ->link()
                    ->url(DomainLogResource::getUrl('index')),
            ]);
    }

    public static function canView(): bool
    {
        return DomainLogResource::canViewAny();
    }

    private function subjectUrl(DomainLog $record): ?string
    {
        if ($record->getSourceEnum() === DomainLogSource::BloodUnit) {
            return app(UnitPageLocator::class)->find((string) $record->subject_ref, Filament::getTenant(), Filament::auth()->user())['url'] ?? null;
        }

        $resource = match ($record->getSourceEnum()) {
            DomainLogSource::BloodDrive => BloodDriveResource::class,
            DomainLogSource::DonationAttempt => DonationAttemptResource::class,
            DomainLogSource::RequestUnit => BloodRequestResource::class,
            default => null,
        };

        $subject = $resource === null ? null : $resource::getEloquentQuery()
            ->find($record->getSourceEnum() === DomainLogSource::RequestUnit ? $record->request_ref : $record->subject_ref);

        return $subject !== null && $resource::canView($subject) ? DomainLogLinks::subject($record) : null;
    }
}
