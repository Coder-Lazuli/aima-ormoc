<?php

use App\Enums\ContactKind;
use App\Filament\Pages\Reports;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\Contact;
use App\Models\User;
use App\Services\Reports\AdminReports;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Tabs;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.9 - the app administrator's reports page: only an active app administrator reads or prints, a print is audited with the
| report and range and no subject while a read is not, a range over a year prints nothing, and nothing names a person, a
| facility or an audit entry.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->admin = User::factory()->withAppAdmin()->create(['profile_id' => T::profile('Admin', 'App')->id]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($this->admin);
});

function adminPrintAudits()
{
    return Audit::query()->whereHas('action', fn ($action) => $action->where('code', 'REPORT_PRINTED'));
}

it('heads the app administrator\'s report with the system, and names no facility (R7.9)', function (): void {
    $facility = T::facility('Header Test Blood Bank');
    $page = Livewire::test(Reports::class)->instance();
    $meta = (fn (): array => $this->reportMeta())->call($page);

    // The administrator's report names the system, never a facility (R7.9).
    expect($meta['headerName'])->toBe('Aima Ormoc')
        ->and($meta['headerLine'])->toBe('App administration')
        ->and(json_encode($meta))->not->toContain($facility->display_name)->not->toContain((string) $facility->full_name);
});

it('renders the selected report inside its native tab with dates in the section header', function (): void {
    $page = Livewire::test(Reports::class)->set('report', 'facilities');
    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    $xpath = new DOMXPath($document);

    expect($xpath->query('//*[@role="tabpanel"]//*[@id="report-facilities"]'))->toHaveCount(1)
        ->and($xpath->query('//*[@id="report-facilities"]//header//input[@type="date"]'))->toHaveCount(2)
        ->and($xpath->query('//*[@id="report-accounts"]'))->toHaveCount(0)
        ->and($xpath->query('//*[@id="report-audit"]'))->toHaveCount(0);
});

it('groups facilities decommissioned with facilities suspended and reactivated in one card', function (): void {
    $page = Livewire::test(Reports::class)->set('report', 'facilities')->assertOk();
    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    $cards = (new DOMXPath($document))->query('//dl[contains(@class, "fi-fdw-details")][contains(., "Facilities suspended")]');

    expect($cards)->toHaveCount(1);
    expect($cards->item(0)->textContent)
        ->toContain('Facilities suspended', 'Facilities reactivated', 'Facilities decommissioned')
        ->not->toContain('Verified facilities added directly');
});

it('renders every summary count, breakdown row and total with native report components', function (string $report): void {
    $figures = [
        'summary' => array_map(
            fn (int $number): array => ['label' => 'Summary measure '.$number, 'count' => 1200 + $number],
            range(1, 11),
        ),
        'tables' => [[
            'title' => 'Counts by access',
            'columns' => ['Access', 'Active', 'Suspended', 'Total'],
            'rows' => [['Donor accounts', 1234, 0, 1234], ['Staff accounts', 5, 2, 7]],
            'totals' => ['Total accounts', 1239, 2, 1241],
        ]],
    ];
    $this->mock(AdminReports::class)
        ->shouldReceive('accounts', 'facilities', 'audit')
        ->andReturn($figures);

    $page = Livewire::test(Reports::class)->set('report', $report)->set('from', '2026-10-01')->assertOk();

    if ($report !== 'audit') {
        foreach (range(1, 11) as $number) {
            $page->assertSee('Summary measure '.$number)->assertSee(number_format(1200 + $number));
        }

        $page->assertSee('fi-fdw-details', false);
    }

    $page->assertSeeInOrder(['Counts by access', 'Donor accounts', '1,234', 'Staff accounts', 'Total accounts', '1,239', '1,241'])
        ->assertSee('fi-in-table-repeatable', false);
})->with(['accounts', 'facilities', 'audit']);

it('places tables and charts in separate native tabs with the table selected by default', function (string $report, array $headings, string $context): void {
    $page = Livewire::test(Reports::class)->assertOk();

    if ($report !== 'accounts') {
        $page->set('report', $report);
    }

    $page->assertSeeInOrder([...array_column($page->instance()->figures()['tables'], 'title'), ...$headings])
        ->assertSee($context)
        ->assertSee('Exact figures are in the Table tab.');

    $reportTabs = $page->instance()->getSchema('content')->getComponents()[0];
    $activeTab = $reportTabs->getChildSchema()->getComponents(withOriginalKeys: true)[$report];
    $section = $activeTab->getChildSchema()->getComponents()[0];
    $presentation = collect($section->getChildSchema()->getComponents())
        ->first(fn ($component): bool => $component instanceof Tabs && $component->getLabel() === 'Report view');

    expect($presentation)->toBeInstanceOf(Tabs::class);
    expect($presentation->getActiveTab())->toBe(1)
        ->and(array_map(fn ($tab): string => $tab->getLabel(), $presentation->getChildSchema()->getComponents()))
        ->toBe(['Table', 'Chart']);

    $panes = $presentation->getChildSchema()->getComponents();
    expect($panes[0]->toHtml())->toContain('fi-in-table-repeatable')->not->toContain('fi-wi-chart');
    expect($panes[1]->toHtml())->toContain('fi-wi-chart')->not->toContain('fi-in-table-repeatable');

    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    expect((new DOMXPath($document))->query('//div[contains(concat(" ", normalize-space(@class), " "), " fi-wi-chart ")]'))
        ->toHaveCount(count($headings));
})->with([
    'accounts' => ['accounts', ['Current accounts by access and state'], 'Counts accounts by role, not people.'],
    'facilities' => ['facilities', ['Current facilities by kind and status'], 'Verified facilities only.'],
    'audit' => ['audit', ['Recorded events over time', 'Recorded events by category'], 'high activity does not mean a security incident.'],
]);

it('labels snapshot charts as current regardless of the selected historical range', function (string $report): void {
    Livewire::test(Reports::class)
        ->set('report', $report)
        ->set('from', '2026-01-01')
        ->set('to', '2026-01-31')
        ->assertSee('Live snapshot, unaffected by the date range.');
})->with(['accounts', 'facilities']);

it('composes audit categories in the summary above a full-width action comparison and chronological detail', function (): void {
    $figures = [
        'summary' => [['label' => 'Events recorded', 'count' => 1204], ['label' => 'Security events', 'count' => 1000]],
        'tables' => [
            ['title' => 'Events by category', 'columns' => ['Category', 'Events'], 'rows' => [['Account', 203], ['Contact', 0], ['Security', 1000], ['Privacy', 0], ['Facility', 0]], 'totals' => ['Total', 1204]],
            ['title' => 'Events by action type', 'columns' => ['Action', 'Category', 'Events'], 'rows' => [['Password changed', 'Security', 1000], ['Account reactivation requested by the account holder', 'Account', 203], ['Legacy event', 'Legacy', 1]]],
            ['title' => 'Events by day', 'columns' => ['Day', 'Events'], 'rows' => [['Oct 1, 2026', 1204], ['Oct 2, 2026', 0]]],
        ],
    ];
    $this->partialMock(AdminReports::class)->shouldReceive('audit')->andReturn($figures);

    $page = Livewire::test(Reports::class)->set('report', 'audit')->assertOk()
        ->assertSeeInOrder(['Events by category', 'Account', 'Contact', 'Security', 'Privacy', 'Facility', 'Events by action type', 'Share of events', 'Password changed', '1,000', '83.1%', 'Account reactivation requested by the account holder', '203', '16.9%', 'Legacy event', '0.1%', 'Total', '1,204', '100.0%', 'Events by day', 'Oct 1, 2026', 'Oct 2, 2026']);

    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    $xpath = new DOMXPath($document);

    $details = $xpath->query('//dl[contains(@class, "fi-fdw-details")]');

    expect($xpath->query('//*[@id="audit-category-overview"]'))->toHaveCount(0);
    expect($details)->toHaveCount(2);
    expect($details->item(0)->textContent)->toContain('Account', 'Contact', 'Security', 'Privacy', 'Facility');
    expect($details->item(1)->textContent)->toContain('Total recorded events', '1,204', 'Busiest day', 'Oct 1, 2026 (1,204)', 'Average per day', '602', 'Days with activity', '1 of 2');
    expect($details->item(0)->getElementsByTagName('table'))->toHaveCount(0);
    expect($xpath->query('//*[@id="audit-action-breakdown"]//table'))->toHaveCount(1);
    expect($xpath->query('//*[@id="audit-time-breakdown"]//table'))->toHaveCount(1);
    expect($page->instance()->figures())->toBe($figures);
});

it('summarizes the audit time breakdown by month, with the average rounded', function (): void {
    $this->partialMock(AdminReports::class)->shouldReceive('audit')->andReturnUsing(
        fn (CarbonInterface $from, CarbonInterface $to): array => [
            'summary' => [['label' => 'Events recorded', 'count' => 1235]],
            'tables' => [[
                'title' => 'Events by month',
                'columns' => ['Month', 'Events'],
                'rows' => [['August 2026', 1235], ['September 2026', 0]],
            ]],
        ],
    );

    Livewire::test(Reports::class)->set('report', 'audit')
        ->assertSee('Events over time')
        ->assertSee('Busiest month')
        ->assertSee('August 2026 (1,235)')
        ->assertSee('Average per month')
        ->assertSee('617.5')
        ->assertSee('Months with activity')
        ->assertSee('1 of 2');
});

it('refreshes audit action shares with the range and handles zero activity', function (): void {
    $this->partialMock(AdminReports::class)->shouldReceive('audit')->andReturnUsing(
        fn (CarbonInterface $from, CarbonInterface $to): array => [
            'summary' => [['label' => 'Events recorded', 'count' => $from->day === 1 ? 3 : 0]],
            'tables' => [
                ['title' => 'Events by category', 'columns' => ['Category', 'Events'], 'rows' => [['Security', $from->day === 1 ? 3 : 0]], 'totals' => ['Total', $from->day === 1 ? 3 : 0]],
                ['title' => 'Events by action type', 'columns' => ['Action', 'Category', 'Events'], 'rows' => [['Password changed', 'Security', $from->day === 1 ? 2 : 0], ['Login failed', 'Security', $from->day === 1 ? 1 : 0]]],
            ],
        ],
    );

    Livewire::test(Reports::class)->set('report', 'audit')
        ->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->assertSee('66.7%')->assertSee('33.3%')
        ->set('from', '2026-10-02')
        ->assertSee('0.0%')->assertDontSee('66.7%')->assertDontSee('100.0%')
        ->assertSee('Nothing was recorded for this report in this range.')
        ->set('to', '2026-10-01')
        ->assertDontSee('Events by action type')->assertDontSee('Share of events');
});

it('refreshes audit chart context with the range and removes charts for invalid dates or another tab', function (): void {
    Livewire::test(Reports::class)
        ->set('report', 'audit')
        ->set('from', '2026-01-01')
        ->set('to', '2026-01-31')
        ->assertSee('Daily event counts')
        ->set('to', '2026-04-30')
        ->assertSee('Monthly event counts')
        ->assertDontSee('Daily event counts')
        ->set('from', '2026-05-01')
        ->assertDontSee('Recorded events over time')
        ->assertDontSee('fi-wi-chart', false)
        ->set('from', '2026-01-01')
        ->assertSee('Recorded events over time')
        ->set('report', 'accounts')
        ->assertDontSee('Recorded events over time')
        ->assertSee('Current accounts by access and state');
});

it('updates the audit category summary when the range changes and hides it for an invalid range', function (): void {
    $this->partialMock(AdminReports::class)->shouldReceive('audit')->andReturnUsing(
        fn (CarbonInterface $from, CarbonInterface $to): array => [
            'summary' => [['label' => 'Events recorded', 'count' => $from->day === 1 ? 1234 : 0]],
            'tables' => [[
                'title' => 'Events by category',
                'columns' => ['Category', 'Events'],
                'rows' => [['Security', $from->day === 1 ? 1234 : 0]],
                'totals' => ['Total', $from->day === 1 ? 1234 : 0],
            ]],
        ],
    );

    Livewire::test(Reports::class)
        ->set('report', 'audit')
        ->set('from', '2026-10-01')
        ->set('to', '2026-10-31')
        ->assertSee('fi-fdw-details', false)
        ->assertSeeInOrder(['Events by category', 'Security', '1,234'])
        ->set('from', '2026-10-02')
        ->assertSee('Nothing was recorded for this report in this range.')
        ->assertDontSee('1,234')
        ->set('to', '2026-10-01')
        ->assertDontSee('fi-fdw-details', false);
});

it('refreshes the summary and tables when the native date controls change', function (): void {
    $this->mock(AdminReports::class)->shouldReceive('accounts')->andReturnUsing(
        fn (User $actor, CarbonInterface $from, CarbonInterface $to): array => [
            'summary' => [['label' => 'Range count '.$from->toDateString(), 'count' => 21]],
            'tables' => [[
                'title' => 'Range breakdown', 'columns' => ['Period', 'Events'],
                'rows' => [[$to->toDateString(), 21]],
            ]],
        ],
    );

    Livewire::test(Reports::class)
        ->set('from', '2026-10-01')
        ->set('to', '2026-10-31')
        ->assertSee('Range count 2026-10-01')
        ->assertSee('2026-10-31')
        ->set('from', '2026-10-02')
        ->assertSee('Range count 2026-10-02')
        ->assertDontSee('Range count 2026-10-01')
        ->set('to', '2026-10-01')
        ->assertDontSee('Range breakdown')
        ->assertDontSee('Range count 2026-10-02')
        ->assertDontSee('fi-fdw-details', false);
});

it('is for an active app administrator only (R7.9)', function (): void {
    expect(Reports::canAccess())->toBeTrue();

    $this->actingAs(User::factory()->withAppAdmin(suspended: true)->create(['profile_id' => T::profile('Gone', 'Admin')->id]));
    expect(Reports::canAccess())->toBeFalse();

    $this->actingAs(T::user(T::profile('Plain', 'User')));
    expect(Reports::canAccess())->toBeFalse();
});

it('audits a print with the report and range and no subject, and a read with nothing (R7.9)', function (): void {
    Livewire::test(Reports::class)->assertOk()->set('report', 'audit');
    expect(adminPrintAudits()->count())->toBe(0);

    Livewire::test(Reports::class)
        ->set('report', 'audit')
        ->set('from', '2026-10-01')
        ->set('to', '2026-10-31')
        ->callAction('printReport')
        ->assertHasNoActionErrors();

    $audit = adminPrintAudits()->sole();

    expect($audit->subject_type)->toBeNull()
        ->and($audit->subject_id)->toBeNull()
        ->and($audit->actor_role->value)->toBe('APP_ADMINISTRATOR')
        ->and($audit->details)->toEqual(['report' => 'audit', 'from' => '2026-10-01', 'to' => '2026-10-31']);
});

it('audits a download with the report, range and format and no subject, and refuses a range over a year (R7.9)', function (string $format): void {
    $downloads = fn () => Audit::query()->whereHas('action', fn ($action) => $action->where('code', 'REPORT_DOWNLOADED'));
    $action = 'download'.ucfirst($format);

    Livewire::test(Reports::class)->set('report', 'accounts')->set('from', '2025-01-01')->set('to', '2026-10-31')->callAction($action)->assertNoFileDownloaded();
    expect($downloads()->count())->toBe(0);

    Livewire::test(Reports::class)
        ->set('report', 'audit')
        ->set('from', '2026-10-01')
        ->set('to', '2026-10-31')
        ->callAction($action)
        ->assertHasNoActionErrors()
        ->assertFileDownloaded('audit-2026-10-01-to-2026-10-31-system.'.$format);

    $audit = $downloads()->sole();

    expect($audit->subject_type)->toBeNull()
        ->and($audit->actor_role->value)->toBe('APP_ADMINISTRATOR')
        ->and($audit->details)->toEqual(['report' => 'audit', 'from' => '2026-10-01', 'to' => '2026-10-31', 'format' => $format]);
})->with(['pdf', 'csv']);

it('refuses a range over a year, and prints nothing for it (R7.9)', function (): void {
    $page = Livewire::test(Reports::class)->set('report', 'facilities')->set('from', '2025-01-01')->set('to', '2026-10-31');

    expect($page->instance()->rangeError())->not->toBeNull();

    $page->callAction('printReport');

    expect(adminPrintAudits()->count())->toBe(0);
});

it('names no person, contact, facility or audit entry on any report (R7.9, R7.3)', function (string $report): void {
    $person = T::user(T::profile('Panganiban', 'Dolores'));
    Contact::create(['contact' => 'dolores.panganiban@example.test', 'kind' => ContactKind::Email->value, 'claiming_user_id' => $person->id]);
    T::facility('Ormoc Blood Bank');
    T::unverifiedFacility('Outreach Station');
    Audit::create([
        'action_id' => AuditActionType::query()->where('code', 'PASSWORD_CHANGED')->value('id'),
        'description' => 'Panganiban, Dolores changed her password',
        'created_at' => now(),
    ]);

    Livewire::test(Reports::class)
        ->set('report', $report)
        ->assertOk()
        ->assertDontSee('Panganiban')->assertDontSee('PANGANIBAN')
        ->assertDontSee('dolores.panganiban@example.test')
        ->assertDontSee('Ormoc Blood Bank')
        ->assertDontSee('Outreach Station');
})->with(['accounts', 'facilities', 'audit']);
