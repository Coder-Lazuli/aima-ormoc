<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Resources\Audit\Pages\ListAudits;
use App\Models\Audit;
use Filament\Actions\Action;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class RecentAuditEventsTable extends TableWidget
{
    protected static ?int $sort = 12;

    protected int|string|array $columnSpan = 'full';

    protected function getTableQuery(): Builder
    {
        return Audit::query()
            ->visibleTo(auth()->user())
            ->with(['actor', 'action'])
            ->latest('created_at')
            ->limit(5);
    }

    protected function getTableColumns(): array
    {
        return [
            TextColumn::make('created_at')
                ->label('When')
                ->moment()
                ->sortable(),

            TextColumn::make('action.code')
                ->label('Action')
                ->badge()
                ->color('gray'),

            TextColumn::make('action.category')
                ->label('Category')
                ->badge(),

            TextColumn::make('subject')
                ->label('Subject')
                ->state(fn (Audit $record): string => $record->subjectSummary())
                ->placeholder('—'),

            TextColumn::make('actor.name')
                ->label('Actor')
                ->placeholder('System'),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Recent audit events')
            ->query($this->getTableQuery())
            ->columns($this->getTableColumns())
            ->recordUrl(fn (Audit $record): string => AuditResource::getUrl('view', ['record' => $record]))
            ->paginated(false)
            ->headerActions([
                Action::make('seeMore')
                    ->label('See more')
                    ->icon(Heroicon::ChevronRight)
                    ->iconPosition(IconPosition::After)
                    ->color('gray')
                    ->link()
                    ->url(ListAudits::getUrl()),
            ]);
    }
}
