<?php

namespace App\Filament\Facility\Resources\Concerns;

use App\Filament\Tables\LinkedTimelineEntry;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

/**
 * Shared shape for the read-only domain-log feeds (a blood unit's history, a
 * donation attempt's timeline).
 *
 * The package renders a native table layout inside each timeline card.
 * A relation manager supplies the table and scopes its records to the owner.
 * LinkedTimelineEntry extends the package card with the request links a card's
 * escaped text cannot carry (B62).
 *
 * Subclasses supply the card title and body, which are the only parts that
 * differ between the two feeds.
 *
 * Read-only by design. Timeline rows are append-only domain facts written
 * inside the recording transactions and are deliberately not creatable,
 * editable, or deletable from the UI.
 */
abstract class TimelineRelationManager extends RelationManager
{
    abstract protected function cardTitle(object $record): string;

    abstract protected function cardContent(object $record): ?string;

    /** Who wrote an entry: the staff member who recorded it, unless a page keeps that from the viewer (a batch's history, R7.4). */
    protected function cardAuthor(object $record): ?string
    {
        return $record->recordedBy?->user?->name;
    }

    /**
     * B62: the references a card links, each a name and where it opens (a null url is a name the viewer may not open).
     *
     * @return list<array{label: string, url: string|null}>
     */
    protected function cardLinks(object $record): array
    {
        return [];
    }

    protected function eventUrl(object $record): ?string
    {
        foreach (array_reverse($this->cardLinks($record)) as $link) {
            if ($link['url'] !== null) {
                return $link['url'];
            }
        }

        return null;
    }

    /** The page above recorded something: the feed is read again (the round trip re-renders the table). */
    #[On('timeline-changed')]
    public function onTimelineChanged(): void {}

    abstract protected function emptyStateHeading(): string;

    protected static ?string $title = 'Timeline';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                // Bound as closures, not field-name strings: the package
                // resolves them with data_get(), which makes Eloquent treat an
                // unresolvable path as a relationship and throw. Closures
                // bypass that entirely.
                LinkedTimelineEntry::make()
                    ->title(fn (object $record): string => $this->cardTitle($record))
                    ->content(fn (object $record): ?string => $this->cardContent($record))
                    ->links(fn (object $record): array => $this->cardLinks($record))
                    ->author(fn (object $record): ?string => $this->cardAuthor($record))
                    ->time(fn (object $record): CarbonInterface => $record->occured_at, 'M j, Y g:i A'),
            ])
            ->recordActions([
                Action::make('viewEvent')
                    ->label('View event')
                    ->icon(Heroicon::OutlinedEye)
                    ->url(fn (object $record): ?string => $this->eventUrl($record))
                    ->visible(fn (object $record): bool => $this->eventUrl($record) !== null)
                    ->alpineClickHandler(<<<'JS'
                        const href = $el.getAttribute('href');
                        if (href?.startsWith('#')) {
                            const target = document.getElementById(href.slice(1));
                            if (target) {
                                $event.preventDefault();
                                close();
                                target.closest('[role=tabpanel]')?.dispatchEvent(new CustomEvent('expand'));
                                $nextTick(() => target.scrollIntoView({
                                    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth',
                                    block: 'start',
                                }));
                            }
                        }
                        JS),
            ])
            ->defaultGroup(Group::make('occured_at')
                ->date()
                ->orderQueryUsing(fn (Builder $query): Builder => $query->orderByDesc('occured_at')))
            ->paginated([5])
            ->asTimeline()
            ->emptyStateHeading($this->emptyStateHeading())
            ->emptyStateDescription($this->emptyStateDescription());
    }

    /**
     * Newest first, with occured_at leading rather than id: staff may backdate
     * an entry to when an event actually happened, so id is only the
     * tie-breaker that keeps same-instant entries stable across pages.
     */
    protected function getTableQuery(): Builder
    {
        return $this->getRelationship()
            ->getQuery()
            ->with('recordedBy.user')
            ->orderByDesc('occured_at')
            ->orderByDesc('id');
    }
}
