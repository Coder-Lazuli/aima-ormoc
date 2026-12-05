<?php

it('keeps the summary, tables and blood type totals in the web and printed reports', function (string $view): void {
    $figures = [
        'summary' => [['label' => 'Recorded units', 'count' => 1234]],
        'median_minutes' => 90,
        'places' => [['place' => 'At the bank', 'started' => 4, 'donated' => 3, 'deferred' => 1, 'cancelled' => 0]],
        'tables' => [[
            'title' => 'By cause',
            'columns' => ['Cause', 'Units'],
            'rows' => [['Expired', 7], ['<script>alert("cause")</script>', 0]],
            'totals' => ['Total discarded', 7],
        ]],
        'matrices' => [[
            'title' => 'Issued units',
            'matrix' => [
                'columns' => ['Red cells'],
                'rows' => [['label' => 'A+', 'cells' => [5], 'total' => 5]],
                'totals' => [5],
                'total' => 5,
            ],
        ]],
    ];

    $report = $this->view('filament.reports.'.$view, [
        'figures' => $figures,
        'title' => 'Collections',
        'owner' => 'App administration',
        'range' => 'Nov 1 to Nov 6, 2026',
        'printedBy' => 'Report administrator',
        'printedAt' => 'Nov 6, 2026 9:00 AM',
        'note' => 'Keep this report locked.',
    ]);

    $report->assertSeeTextInOrder([
        'Recorded units', '1,234', 'Median time to fill', '1h 30m',
        'Donations', 'At the bank', '4', '3', '1', '0',
        'By cause', 'Expired', '7', 'Total discarded', '7',
        'Issued units, by blood type and component', 'Red cells', 'A+', '5', '5', 'Total', '5', '5',
    ])
        ->assertSee('<script>alert("cause")</script>')
        ->assertDontSee('<script>alert("cause")</script>', false)
        ->assertDontSeeText('Nothing was recorded for this report in this range.');
})->with(['body', 'print']);

it('shows an empty report and an unavailable median when nothing was recorded', function (): void {
    $report = $this->view('filament.reports.body', [
        'figures' => ['summary' => [['label' => 'Recorded units', 'count' => 0]], 'median_minutes' => null],
    ]);

    $report->assertSeeTextInOrder([
        'Nothing was recorded for this report in this range.', 'Recorded units', '0', 'Median time to fill', '—',
    ])->assertDontSee('<table', false);
});
