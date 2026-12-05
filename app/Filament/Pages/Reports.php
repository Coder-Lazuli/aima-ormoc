<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasReportDownloads;
use App\Filament\Concerns\HasReportRange;
use App\Filament\Widgets\AdminReportChartWidget;
use App\Filament\Widgets\ReportSummaryWidget;
use App\Models\User;
use App\Services\Access\GrantableAccess;
use App\Services\AuditService;
use App\Services\Reports\AdminReports;
use App\Services\Reports\ReportHeader;
use BackedEnum;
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
 * R7.9 - the app administrator's reports: accounts, facilities and audit activity, over a date range, as counts only.
 * An active app administrator reads and prints them; a print is audited, with no subject. Nothing is stored.
 */
class Reports extends Page
{
    use HasReportDownloads;
    use HasReportRange;

    protected static ?string $title = 'Reports';

    protected static ?string $navigationLabel = 'Reports';

    protected static string|UnitEnum|null $navigationGroup = 'Audit & Compliance';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'reports';

    public function mount(): void
    {
        $this->report = 'accounts';
    }

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && app(GrantableAccess::class)->isActiveAppAdmin($user);
    }

    /**
     * @return array<string, string>
     */
    public function reportOptions(): array
    {
        return [
            'accounts' => 'Accounts',
            'facilities' => 'Facilities',
            'audit' => 'Audit activity',
        ];
    }

    /** What the page says about what these are. */
    public function scopeNote(): string
    {
        return 'Counts only: no person, facility or audit entry is named. Read when the page is opened or the range is changed.';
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

        $reports = app(AdminReports::class);

        return match ($this->selectedReport()) {
            'facilities' => $reports->facilities($this->rangeFrom(), $this->rangeTo()),
            'audit' => $reports->audit($this->rangeFrom(), $this->rangeTo()),
            default => $reports->accounts(Filament::auth()->user(), $this->rangeFrom(), $this->rangeTo()),
        };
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
                            ->afterHeader([
                                Grid::make(['default' => 1, 'sm' => 2])->schema([
                                    DatePicker::make('from')->label(__('From'))->native()->live(),
                                    DatePicker::make('to')->label(__('To'))->native()->live(),
                                ]),
                            ])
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
        $tables = $figures['tables'] ?? [];
        $summaryGroups = collect($summary)->chunk(max(1, (int) ceil(count($summary) / 4)));

        if ($report === 'facilities' && $summary !== []) {
            $summaryGroups = collect($summary)->take(4)->chunk(2)
                ->push(collect($summary)->slice(4)->values())
                ->filter(fn (Collection $lines): bool => $lines->isNotEmpty());
        }

        return [
            Text::make($error ?? $this->rangeLabel().'. '.$this->scopeNote())
                ->color($error === null ? 'gray' : 'danger'),
            Text::make(__('Nothing was recorded for this report in this range.'))
                ->color('gray')
                ->visible($figures !== null && collect($summary)->sum('count') === 0),
            Grid::make(['default' => 1, 'md' => 2, 'xl' => $report === 'audit' ? 2 : max(1, $summaryGroups->count())])
                ->schema($report === 'audit' ? [
                    Livewire::make(ReportSummaryWidget::class, [
                        'lines' => $this->auditCategoryLines($tables),
                        'heading' => __('Events by category'),
                    ])->key('audit-report-categories-'.$this->from.'-'.$this->to),
                    Livewire::make(ReportSummaryWidget::class, [
                        'lines' => $this->auditTimeLines($tables),
                        'heading' => __('Events over time'),
                    ])->key('audit-report-time-'.$this->from.'-'.$this->to),
                ] : $summaryGroups
                    ->map(fn (Collection $lines, int $index): Livewire => Livewire::make(ReportSummaryWidget::class, [
                        'lines' => $lines->map(fn (array $line): array => ['label' => $line['label'], 'value' => $line['count']])->values()->all(),
                    ])->key('report-summary-'.$report.'-'.$this->from.'-'.$this->to.'-'.$index))
                    ->all())
                ->visible($figures !== null),
            Tabs::make(__('Report view'))
                ->activeTab(1)
                ->tabs([
                    Tab::make(__('Table'))->schema([
                        Grid::make(['default' => 1, 'xl' => $report === 'audit' ? 1 : max(1, count($tables))])
                            ->schema($report === 'audit'
                                ? $this->auditReportTables($tables)
                                : array_map(fn (array $table, int $index): Section => $this->reportTable($table, $index), $tables, array_keys($tables))),
                    ]),
                    Tab::make(__('Chart'))->schema([
                        Grid::make(['default' => 1, 'xl' => $report === 'audit' ? 2 : 1])
                            ->schema($figures === null ? [] : $this->reportCharts($report, $tables)),
                    ]),
                ])
                ->visible($figures !== null),
        ];
    }

    /**
     * The audit report's category counts, for the summary beside its totals.
     *
     * @param  list<array<string, mixed>>  $tables
     * @return list<array{label: string, value: int|string}>
     */
    private function auditCategoryLines(array $tables): array
    {
        $categories = collect($tables)->first(
            fn (array $table): bool => ($table['columns'][0] ?? null) === 'Category',
        );

        return array_map(
            fn (array $row): array => ['label' => $row[0], 'value' => (int) $row[1]],
            $categories['rows'] ?? [],
        );
    }

    /**
     * The audit report's time breakdown, reduced to the derived facts the summary shows.
     *
     * @param  list<array<string, mixed>>  $tables
     * @return list<array{label: string, value: int|string}>
     */
    private function auditTimeLines(array $tables): array
    {
        $time = collect($tables)->first(
            fn (array $table): bool => in_array($table['columns'][0] ?? null, ['Day', 'Month'], true),
        );

        if ($time === null || $time['rows'] === []) {
            return [];
        }

        $isMonth = $time['columns'][0] === 'Month';
        $counts = array_map(fn (array $row): int => (int) $row[1], $time['rows']);
        $total = array_sum($counts);
        $periods = count($counts);
        $busiest = (int) array_search(max($counts), $counts, true);
        $average = $total / $periods;

        return [
            ['label' => __('Total recorded events'), 'value' => $total],
            ['label' => $isMonth ? __('Busiest month') : __('Busiest day'), 'value' => $total > 0
                ? $time['rows'][$busiest][0].' ('.number_format($counts[$busiest]).')'
                : __('None')],
            ['label' => $isMonth ? __('Average per month') : __('Average per day'), 'value' => $average === (int) $average
                ? (int) $average
                : number_format($average, 1)],
            ['label' => $isMonth ? __('Months with activity') : __('Days with activity'), 'value' => count(array_filter($counts)).' of '.$periods],
        ];
    }

    /**
     * @param  list<array{title: string, columns: list<string>, rows: list<list<string|int>>, totals?: list<string|int>}>  $tables
     * @return list<Livewire>
     */
    private function reportCharts(string $report, array $tables): array
    {
        if ($report !== 'audit') {
            $isAccounts = $report === 'accounts';

            return [
                Livewire::make(AdminReportChartWidget::class, [
                    'table' => $tables[0] ?? [],
                    'stacked' => true,
                    'chartHeading' => $isAccounts
                        ? __('Current accounts by access and state')
                        : __('Current facilities by kind and status'),
                    'chartDescription' => __('Live snapshot, unaffected by the date range.').' '.($isAccounts
                        ? __('Counts accounts by role, not people.')
                        : __('Verified facilities only.')),
                ])->key('report-chart-'.$report.'-'.$this->from.'-'.$this->to),
            ];
        }

        $timeline = collect($tables)->first(
            fn (array $table): bool => in_array($table['columns'][0] ?? null, ['Day', 'Month'], true),
        ) ?? [];
        $categories = collect($tables)->first(
            fn (array $table): bool => ($table['columns'][0] ?? null) === 'Category',
        ) ?? [];
        $periodDescription = ($timeline['columns'][0] ?? 'Day') === 'Day'
            ? __('Daily event counts')
            : __('Monthly event counts');

        return [
            Livewire::make(AdminReportChartWidget::class, [
                'table' => $timeline,
                'chartType' => 'line',
                'chartHeading' => __('Recorded events over time'),
                'chartDescription' => $periodDescription.'. '.__('Events, not people; high activity does not mean a security incident. Zero periods included; edge periods may be partial.'),
            ])->key('report-chart-audit-timeline-'.$this->from.'-'.$this->to),
            Livewire::make(AdminReportChartWidget::class, [
                'table' => $categories,
                'chartHeading' => __('Recorded events by category'),
                'chartDescription' => __('Event counts per category for the selected range.'),
            ])->key('report-chart-audit-categories-'.$this->from.'-'.$this->to),
        ];
    }

    /**
     * @param  list<array{title: string, columns: list<string>, rows: list<list<string|int>>, totals?: list<string|int>}>  $tables
     * @return list<Section>
     */
    private function auditReportTables(array $tables): array
    {
        $sections = [];

        foreach ($tables as $index => $table) {
            // The category counts sit in the summary, not the table tab.
            if ($table['columns'][0] === 'Category') {
                continue;
            }

            if ($table['columns'][0] === 'Action') {
                $total = array_sum(array_column($table['rows'], 2));
                $table['columns'][] = 'Share of events';
                $table['rows'] = array_map(
                    fn (array $row): array => [...$row, number_format($total > 0 ? $row[2] / $total * 100 : 0, 1).'%'],
                    $table['rows'],
                );
                $table['totals'] = ['Total', '', $total, $total > 0 ? '100.0%' : '0.0%'];
                $sections[] = $this->reportTable($table, $index, audit: true)
                    ->id('audit-action-breakdown')
                    ->description(__('Most recorded first. Share is of all events in this range; rounded shares may not add up to 100%.'));

                continue;
            }

            $sections[] = $this->reportTable($table, $index, audit: true)
                ->id('audit-time-breakdown');
        }

        return $sections;
    }

    /** @param array{title: string, columns: list<string>, rows: list<list<string|int>>, totals?: list<string|int>} $table */
    private function reportTable(array $table, int $index, bool $audit = false): Section
    {
        $rows = array_map(fn (array $row): array => ['cells' => $row, 'is_total' => false], $table['rows']);

        if (! empty($table['totals'])) {
            $rows[] = ['cells' => $table['totals'], 'is_total' => true];
        }

        return Section::make(__($table['title']))
            ->compact()
            ->contained(false)
            ->schema([
                RepeatableEntry::make('report_table_'.$index)
                    ->hiddenLabel()
                    ->state($rows)
                    ->table(array_map(
                        fn (string $label, int $column): TableColumn => TableColumn::make(__($label))
                            ->wrapHeader()
                            ->alignment($column === 0 || ($audit && $label === 'Category') ? Alignment::Start : Alignment::End),
                        $table['columns'],
                        array_keys($table['columns']),
                    ))
                    ->schema(array_map(
                        fn (int $column): TextEntry => TextEntry::make('cells.'.$column)
                            ->label(__($table['columns'][$column]))
                            ->formatStateUsing(fn (mixed $state): string => is_int($state) ? number_format($state) : (string) $state)
                            ->weight(fn (Get $get): FontWeight => $get('is_total') ? FontWeight::SemiBold : FontWeight::Normal)
                            ->badge(fn (Get $get): bool => $audit && $table['columns'][$column] === 'Category' && ! $get('is_total'))
                            ->color($audit ? 'gray' : null)
                            ->alignment($column === 0 || ($audit && $table['columns'][$column] === 'Category') ? Alignment::Start : Alignment::End)
                            ->extraAttributes($audit ? ['class' => 'tabular-nums'] : []),
                        array_keys($table['columns']),
                    )),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('printReport')
                ->label('Print report')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->rateLimit(10)
                ->action(function (): void {
                    // Only an active app administrator reaches the page; a crafted call is turned away here too.
                    abort_unless(static::canAccess(), 403);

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
        return static::canAccess();
    }

    /** @return array<string, string> */
    protected function reportMeta(): array
    {
        return [
            ...ReportHeader::forSystem(),
            'owner' => 'App administration',
            'title' => $this->reportOptions()[$this->selectedReport()],
            'range' => $this->rangeLabel(),
            'printedBy' => (string) Filament::auth()->user()?->getFilamentName(),
            'printedAt' => now()->format('M j, Y g:i A'),
            'note' => "This report holds the system's registry and audit figures: keep it locked, share it only as your duties and the law require, and shred it when it is no longer needed. It names no person, facility or audit entry.",
        ];
    }

    protected function auditReportDownload(string $format): void
    {
        $this->auditReport('REPORT_DOWNLOADED', 'Downloaded the '.$this->reportOptions()[$this->selectedReport()].' report as a '.strtoupper($format).'.', ['format' => $format]);
    }

    protected function reportFileScope(): string
    {
        return 'system';
    }

    /**
     * R7.9: each print and each download is audited, with the report and its range (and the format) and no subject.
     *
     * @param  array<string, string>  $extra
     */
    private function auditReport(string $code, string $description, array $extra): void
    {
        app(AuditService::class)->record(
            code: $code,
            description: $description,
            details: ['report' => $this->selectedReport(), 'from' => $this->from, 'to' => $this->to] + $extra,
            actor: Filament::auth()->user(),
        );
    }
}
