<?php

namespace App\Filament\Facility\Pages;

use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\HasReportDownloads;
use App\Filament\Concerns\HasReportRange;
use App\Filament\Widgets\FacilityReportChartWidget;
use App\Filament\Widgets\ReportSummaryWidget;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Services\AuditService;
use App\Services\Reports\FacilityReports;
use App\Services\Reports\ReportHeader;
use App\Support\ActorRole;
use BackedEnum;
use Carbon\CarbonInterval;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Js;
use UnitEnum;

/**
 * R7.8 - the facility's reports: stock on hand, collections, issued and moved, discards, requests. One at a time, over a
 * date range (stock is as of now), as counts only. Any staff of the facility reads them; an administrator prints one,
 * which is audited. Nothing is stored.
 */
class Reports extends Page
{
    use HasGroupedBreadcrumbs;
    use HasReportDownloads;
    use HasReportRange;

    protected static ?string $title = 'Reports';

    protected static ?string $navigationLabel = 'Reports';

    protected static string|UnitEnum|null $navigationGroup = 'Audit & Compliance';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'reports';

    public function mount(): void
    {
        $this->report = 'stock';
    }

    public static function canAccess(): bool
    {
        $staff = Filament::auth()->user()?->bsfStaffAccount;
        $facility = Filament::getTenant();

        return $staff instanceof BsfStaffAccount
            && ! $staff->suspended
            && $facility instanceof BsfVerified
            && $facility->status === BsfStatus::Active;
    }

    /**
     * The reports this facility has: collections are a blood bank's, since a station records no donations (R4.4).
     *
     * @return array<string, string>
     */
    public function reportOptions(): array
    {
        return array_filter([
            'stock' => 'Stock on hand',
            'collections' => $this->facility()->kind === BsfKind::BloodBank ? 'Collections' : null,
            'movement' => 'Issued and moved',
            'discards' => 'Discards',
            'requests' => 'Requests',
        ]);
    }

    /** Stock is as of now. */
    public function rangeless(): bool
    {
        return $this->selectedReport() === 'stock';
    }

    /** Stock is as of now, so only the other reports take a range. */
    public function reportTakesRange(string $report): bool
    {
        return $report !== 'stock';
    }

    /** What the page says about whose records these are. */
    public function scopeNote(): string
    {
        return "Counts only, for this facility's own records. Read when the page is opened or the range is changed.";
    }

    public function content(Schema $schema): Schema
    {
        $figures = $this->figures();

        return $schema->components([
            Tabs::make(__('Reports'))
                ->livewireProperty('report')
                ->contained(false)
                ->tabs(collect($this->reportOptions())->map(
                    fn (string $label, string $report): Tab => Tab::make(__($label))->schema([
                        Section::make(__($label))
                            ->id('report-'.$report)
                            ->contained(false)
                            ->afterHeader($this->reportTakesRange($report) ? [
                                Grid::make(['default' => 1, 'sm' => 2])->schema([
                                    DatePicker::make('from')->label(__('From'))->native()->live(),
                                    DatePicker::make('to')->label(__('To'))->native()->live(),
                                ]),
                            ] : [])
                            ->schema(fn (): array => $this->reportContent($report, $figures)),
                    ]),
                )->all()),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $figures
     * @return list<Component>
     */
    private function reportContent(string $report, ?array $figures): array
    {
        $error = $this->rangeError();
        $summary = $figures['summary'] ?? [];
        $nothing = $figures !== null
            && collect($summary)->sum('count') === 0
            && ($figures['median_minutes'] ?? null) === null;
        $tables = $this->reportTables($report, $figures);

        return [
            Text::make($error ?? ($this->reportTakesRange($report) ? $this->rangeLabel().'.' : __('As of now.')).' '.$this->scopeNote())
                ->color($error === null ? 'gray' : 'danger'),
            Text::make(__('Nothing was recorded for this report in this range.'))
                ->color('gray')
                ->visible($nothing),
            $this->summaryGrid($report, $figures),
            ...($report === 'requests' && $figures !== null ? $this->reportCharts($report, $figures) : []),
            ...($tables === [] ? [] : [$this->presentationTabs($report, $figures, $tables)]),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $figures
     */
    private function summaryGrid(string $report, ?array $figures): Grid
    {
        $lines = collect($figures['summary'] ?? [])
            ->map(fn (array $line): array => ['label' => $line['label'], 'value' => $line['count']]);

        if (array_key_exists('median_minutes', $figures ?? [])) {
            $minutes = $figures['median_minutes'];

            $lines->push([
                'label' => 'Median time to fill',
                'value' => $minutes === null ? '—' : CarbonInterval::minutes($minutes)->cascade()->forHumans(short: true, parts: 2),
            ]);
        }

        $groups = $lines->chunk(max(1, (int) ceil($lines->count() / 4)));

        return Grid::make(['default' => 1, 'md' => 2, 'xl' => max(1, $groups->count())])
            ->schema($groups
                ->map(fn (Collection $group, int $index): Livewire => Livewire::make(ReportSummaryWidget::class, [
                    'lines' => $group->values()->all(),
                ])->key('report-summary-'.$report.'-'.$this->from.'-'.$this->to.'-'.$index))
                ->all())
            ->visible($figures !== null);
    }

    /**
     * Each report's counts as native Table and Chart panes, as the admin reports do.
     *
     * @param  array<string, mixed>|null  $figures
     * @param  list<Section>  $tables
     */
    private function presentationTabs(string $report, ?array $figures, array $tables): Tabs
    {
        return Tabs::make(__('Report view'))
            ->activeTab(1)
            ->tabs([
                Tab::make(__('Table'))->schema($tables),
                Tab::make(__('Chart'))->schema($figures === null ? [] : [
                    Grid::make(['default' => 1, 'xl' => 2])->schema($this->reportCharts($report, $figures)),
                ]),
            ])
            ->visible($figures !== null);
    }

    /**
     * Blood type by component breakdowns, or independent request measures. Only stock is a live snapshot.
     *
     * @param  array<string, mixed>  $figures
     * @return list<Livewire>
     */
    private function reportCharts(string $report, array $figures): array
    {
        if ($report === 'requests') {
            return [Livewire::make(FacilityReportChartWidget::class, [
                'table' => [
                    'columns' => [__('Measure'), __('Requests')],
                    'rows' => array_map(fn (array $line): array => [$line['label'], $line['count']], $figures['summary']),
                ],
                'chartHeading' => __('Request activity'),
                'figuresNote' => 'Exact figures are in the summary above.',
                'chartDescription' => __('Counts in the selected range. Measures overlap: emergencies are among requests made; filled and cancelled requests may have been made earlier. Counts are not parts of a total.'),
            ])->key('report-chart-requests-'.$this->from.'-'.$this->to)->columnSpanFull()];
        }

        $snapshot = $report === 'stock';
        $charts = [];

        if (! empty($figures['places'])) {
            $charts[] = Livewire::make(FacilityReportChartWidget::class, [
                'table' => [
                    'columns' => [__('Where'), __('Started'), __('Donated'), __('Deferred'), __('Cancelled')],
                    'rows' => array_map(fn (array $place): array => [$place['place'], $place['started'], $place['donated'], $place['deferred'], $place['cancelled']], $figures['places']),
                ],
                'chartHeading' => __('Donations'),
                'chartDescription' => __('Counts in the selected range. Started counts use the start date; donated, deferred and cancelled counts use the end date. Measures are shown separately and should not be added together.'),
            ])->key('report-chart-donations-'.$this->from.'-'.$this->to);
        }

        return [...$charts, ...collect($figures['matrices'] ?? [])
            ->map(function (array $entry, int $index) use ($report, $snapshot): Livewire {
                $matrix = $entry['matrix'];

                return Livewire::make(FacilityReportChartWidget::class, [
                    'table' => [
                        'columns' => [__('Blood type'), ...array_values($matrix['columns']), __('Total')],
                        'rows' => array_map(
                            fn (array $row): array => [$row['label'], ...array_values($row['cells']), $row['total']],
                            array_values($matrix['rows']),
                        ),
                    ],
                    'stacked' => true,
                    'chartHeading' => __($entry['title']),
                    'chartDescription' => $snapshot ? __('Live snapshot, unaffected by the date range.') : __('Counts in the selected range.'),
                ])->key('report-chart-'.$report.'-'.$index.'-'.$this->from.'-'.$this->to);
            })
            ->values()
            ->all()];
    }

    /**
     * @param  array<string, mixed>|null  $figures
     * @return list<Section>
     */
    private function reportTables(string $report, ?array $figures): array
    {
        if ($figures === null) {
            return [];
        }

        $sections = [];

        if (! empty($figures['places'])) {
            $places = $figures['places'];

            $sections[] = $this->reportTable(
                __('Donations'),
                [__('Where'), __('Started'), __('Donated'), __('Deferred'), __('Cancelled')],
                array_map(fn (array $place): array => [$place['place'], $place['started'], $place['donated'], $place['deferred'], $place['cancelled']], $places),
                [__('Total'), ...array_map(fn (string $column): int => array_sum(array_column($places, $column)), ['started', 'donated', 'deferred', 'cancelled'])],
                'places',
            );
        }

        foreach ($figures['matrices'] ?? [] as $index => $entry) {
            $matrix = $entry['matrix'];

            $sections[] = $this->reportTable(
                __($entry['title']).', '.__('by blood type and component'),
                [__('Blood type'), ...array_values($matrix['columns']), __('Total')],
                array_map(fn (array $row): array => [$row['label'], ...array_values($row['cells']), $row['total']], array_values($matrix['rows'])),
                [__('Total'), ...array_values($matrix['totals']), $matrix['total']],
                $report.'-'.$index,
            );
        }

        return $sections;
    }

    /**
     * A plain counts table with a total row.
     *
     * @param  list<string>  $columns
     * @param  list<list<string|int>>  $rows
     * @param  list<string|int>  $totals
     */
    private function reportTable(string $title, array $columns, array $rows, array $totals, string $key): Section
    {
        $state = array_map(fn (array $row): array => ['cells' => $row, 'is_total' => false], $rows);
        $state[] = ['cells' => $totals, 'is_total' => true];

        return Section::make($title)
            ->compact()
            ->contained(false)
            ->schema([
                RepeatableEntry::make('report_table_'.$key)
                    ->hiddenLabel()
                    ->state($state)
                    ->table(array_map(
                        fn (string $label, int $column): TableColumn => TableColumn::make($label)
                            ->wrapHeader()
                            ->alignment($column === 0 ? Alignment::Start : Alignment::End),
                        $columns,
                        array_keys($columns),
                    ))
                    ->schema(array_map(
                        fn (int $column): TextEntry => TextEntry::make('cells.'.$column)
                            ->label($columns[$column])
                            ->formatStateUsing(fn (mixed $state): string => is_int($state) ? number_format($state) : (string) $state)
                            ->weight(fn (Get $get): FontWeight => $get('is_total') ? FontWeight::SemiBold : FontWeight::Normal)
                            ->alignment($column === 0 ? Alignment::Start : Alignment::End),
                        array_keys($columns),
                    )),
            ]);
    }

    /**
     * The open report's figures, or null while the range is not readable.
     *
     * @return array<string, mixed>|null
     */
    public function figures(): ?array
    {
        if ($this->rangeError() !== null) {
            return null;
        }

        $reports = app(FacilityReports::class);
        $facility = $this->facility();

        return match ($this->selectedReport()) {
            'collections' => $reports->collections($facility, $this->rangeFrom(), $this->rangeTo()),
            'movement' => $reports->movement($facility, $this->rangeFrom(), $this->rangeTo()),
            'discards' => $reports->discards($facility, $this->rangeFrom(), $this->rangeTo()),
            'requests' => $reports->requests($facility, $this->rangeFrom(), $this->rangeTo()),
            default => $reports->stock($facility),
        };
    }

    public function canPrint(): bool
    {
        return Filament::auth()->user()?->bsfStaffAccount?->role === BsfStaffRole::Administrator->value;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('printReport')
                ->label('Print report')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->visible(fn (): bool => $this->canPrint())
                ->rateLimit(10)
                ->action(function (): void {
                    // The button is only offered to an administrator; a crafted call is turned away here.
                    abort_unless($this->canPrint(), 403);

                    $error = $this->rangeError();
                    $figures = $this->figures();

                    if ($figures === null) {
                        Notification::make()->danger()->title('The report was not printed')->body($error)->send();

                        return;
                    }

                    $this->auditReport('REPORT_PRINTED', 'Printed the '.$this->reportOptions()[$this->selectedReport()].' report.', []);

                    $html = view('filament.reports.print', $this->reportMeta() + ['figures' => $figures])->render();

                    $this->js('window.printReport('.Js::from($html).')');
                }),
            $this->downloadReportAction(),
        ];
    }

    public function canDownload(): bool
    {
        return $this->canPrint();
    }

    /** @return array<string, string> */
    protected function reportMeta(): array
    {
        return [
            ...ReportHeader::forFacility($this->facility()),
            'owner' => $this->facility()->display_name,
            'title' => $this->reportOptions()[$this->selectedReport()],
            'range' => $this->rangeless() ? 'As of '.now()->format('M j, Y g:i A') : $this->rangeLabel(),
            'printedBy' => (string) Filament::auth()->user()?->getFilamentName(),
            'printedAt' => now()->format('M j, Y g:i A'),
            'note' => "This report holds the facility's own figures: keep it locked, share it only as your duties and the law require, and shred it when it is no longer needed. It names no donor or patient.",
        ];
    }

    protected function auditReportDownload(string $format): void
    {
        $this->auditReport('REPORT_DOWNLOADED', 'Downloaded the '.$this->reportOptions()[$this->selectedReport()].' report as a '.strtoupper($format).'.', ['format' => $format]);
    }

    protected function reportFileScope(): string
    {
        return 'facility-'.$this->facility()->bsf_id;
    }

    /**
     * R7.8: each print and each download is audited, with the report and its range (and the format); the subject is the facility.
     *
     * @param  array<string, string>  $extra
     */
    private function auditReport(string $code, string $description, array $extra): void
    {
        $actor = Filament::auth()->user();
        $isStock = $this->rangeless();

        app(AuditService::class)->record(
            code: $code,
            subjectType: 'blood_service_facilities',
            subjectId: $this->facility()->bsf_id,
            description: $description,
            details: ['report' => $this->selectedReport(), 'from' => $isStock ? null : $this->from, 'to' => $isStock ? null : $this->to] + $extra,
            actor: $actor,
            actorRole: ActorRole::forFacilityStaff($actor?->bsfStaffAccount)->value,
        );
    }

    private function facility(): BsfVerified
    {
        $facility = Filament::getTenant();

        abort_unless($facility instanceof BsfVerified, 403);

        return $facility;
    }
}
