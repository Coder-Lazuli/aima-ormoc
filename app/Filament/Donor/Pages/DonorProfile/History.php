<?php

namespace App\Filament\Donor\Pages\DonorProfile;

use App\Filament\Donor\Clusters\DonorProfileCluster;
use App\Filament\Donor\Pages\Home;
use App\Filament\Donor\Resources\DonationVisits\DonationVisitResource;
use App\Models\User;
use App\Services\Donors\DonorSelfServiceRead;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

/**
 * History: the donor's past donation visits, newest first.
 *
 * Reads through DonorSelfServiceRead so the R4.3 field allow-list holds
 * exactly as on Home: visit descriptions and aggregate progress only, never
 * clinical detail or another donor's rows.
 *
 * @phpstan-import-type DonorVisit from DonorSelfServiceRead
 */
class History extends Page
{
    use WithPagination;

    protected static ?string $cluster = DonorProfileCluster::class;

    protected static ?string $title = 'History';

    protected static ?string $navigationLabel = 'History';

    protected static ?int $navigationSort = 5;

    #[Url(except: 'all')]
    public mixed $outcome = 'all';

    #[Url(except: '')]
    public mixed $year = '';

    public function updatingOutcome(): void
    {
        $this->resetPage();
    }

    public function updatingYear(): void
    {
        $this->resetPage();
    }

    public function content(Schema $schema): Schema
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $read = app(DonorSelfServiceRead::class);
        $years = $read->historyYears($user);
        $this->normalizeFilters($years);

        /** @var LengthAwarePaginator<int, DonorVisit> $history */
        $history = $read->history($user, ['outcome' => $this->outcome, 'year' => $this->year]);
        $hasHistory = $history->total() > 0
            || (($this->outcome !== 'all' || $this->year !== '') && $read->history($user)->total() > 0);

        $visits = array_map(
            fn (array $visit): Section => Section::make($visit['started_at'])
                ->key('past-visit-'.$visit['id'])
                ->description(implode(' · ', array_filter([$visit['site_name'], $visit['source'], $visit['duration']])))
                ->compact()
                ->dense()
                ->secondary()
                ->afterHeader([
                    Action::make('viewVisit'.$visit['id'])
                        ->label('View visit')
                        ->button()
                        ->color('gray')
                        ->icon(Heroicon::ChevronRight)
                        ->iconPosition(IconPosition::After)
                        ->labeledFrom('lg')
                        ->url(DonationVisitResource::getUrl('view', ['record' => $visit['id']], panel: 'donor')),
                ])
                ->schema([
                    Text::make($visit['status'])
                        ->badge()
                        ->color($visit['status_color'])
                        ->icon($visit['status_icon']),
                    Section::make('Visit updates')
                        ->contained(false)
                        ->compact()
                        ->collapsible()
                        ->collapsed()
                        ->schema([$this->visitTimeline($visit['timeline'])]),
                ]),
            $history->items(),
        );

        return $schema->components([
            Callout::make('Visit in progress')
                ->description('Follow your current visit on Home.')
                ->color('info')
                ->icon(Heroicon::OutlinedClock)
                ->visible($read->currentVisit($user) !== null)
                ->footerActions([
                    Action::make('currentVisit')->label('Go to Home')
                        ->url(Home::getUrl(panel: 'donor'))
                        ->color('info'),
                ]),
            Section::make('Donation history')
                ->key('donation-history')
                ->description('Past visits, newest first. Expand visit updates to see what happened.')
                ->schema([
                    Tabs::make('Outcome')
                        ->livewireProperty('outcome')
                        ->contained(false)
                        ->tabs([
                            'all' => Tab::make('All'),
                            'donated' => Tab::make('Donated'),
                            'deferred' => Tab::make('Deferred'),
                            'cancelled' => Tab::make('Cancelled'),
                        ]),
                    Grid::make(['default' => 2, 'sm' => 4])
                        ->schema([
                            Select::make('year')
                                ->label('Year')
                                ->hiddenLabel()
                                ->options(['' => 'All years'] + array_combine($years, $years))
                                ->selectablePlaceholder(false)
                                ->live(debounce: '500ms'),
                        ]),
                    ...$visits,
                    EmptyState::make('No donation visits yet.')
                        ->description('Staff record your visits at the facility.')
                        ->icon(Heroicon::OutlinedClock)
                        ->contained(false)
                        ->visible(! $hasHistory),
                    EmptyState::make('No visits match these filters')
                        ->icon(Heroicon::OutlinedFunnel)
                        ->contained(false)
                        ->visible($history->isEmpty() && $hasHistory),
                    View::make('filament.donor.partials.pagination')
                        ->viewData(['paginator' => $history])
                        ->visible($history->hasPages()),
                ])
                ->footerActions([
                    Action::make('clearFilters')
                        ->label('Clear filters')
                        ->visible($history->isEmpty() && $hasHistory)
                        ->action(function (): void {
                            $this->outcome = 'all';
                            $this->year = '';
                            $this->resetPage();
                            $this->redirect(static::getUrl(panel: 'donor'));
                        }),
                ]),
        ]);
    }

    /** @param list<int> $years */
    private function normalizeFilters(array $years): void
    {
        if (! is_string($this->outcome) || ! in_array($this->outcome, ['all', 'donated', 'deferred', 'cancelled'], true)) {
            $this->outcome = 'all';
        }

        $this->year = (is_int($this->year) || (is_string($this->year) && ctype_digit($this->year)))
            && in_array((int) $this->year, $years, true)
            ? (string) (int) $this->year
            : '';
    }

    /** @param list<array{action: string, description: string, occured_at: string}> $timeline */
    private function visitTimeline(array $timeline): View
    {
        return View::make('filament.donor.partials.visit-timeline')
            ->viewData(['timeline' => $timeline]);
    }
}
