<?php

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Pages\Reports;
use App\Filament\Widgets\FacilityReportChartWidget;
use App\Models\Audit;
use App\Models\BloodDrive;
use App\Models\DonationAttempt;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.8 - the reports page: any staff reads, a blood station has no collections, a range is at most a year, and an
| administrator's print is audited (the report and its range) while reading is not. Nothing it shows names a person.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->station = T::facility('Outreach Station', BsfKind::BloodStation);
    $this->adminUser = T::user(T::profile('Head', 'Bank'));
    $this->admin = T::staff($this->adminUser, $this->bank, 'ADMINISTRATOR');
    $this->clerkUser = T::user(T::profile('Clerk', 'Bank'));
    T::staff($this->clerkUser, $this->bank, 'STAFF');
    $this->stationUser = T::user(T::profile('Head', 'Station'));
    T::staff($this->stationUser, $this->station, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->adminUser, 'facility');
    Filament::setTenant($this->bank);
});

function printAudits(): int
{
    return Audit::query()->whereHas('action', fn ($action) => $action->where('code', 'REPORT_PRINTED'))->count();
}

it('heads the facility\'s report with its full name and its logo (R7.8)', function (): void {
    Storage::fake('public');
    $image = imagecreatetruecolor(40, 40);
    ob_start();
    imagepng($image);
    Storage::disk('public')->put('bsf/logos/head.png', (string) ob_get_clean());
    DB::table('bsf_verified')->where('id', $this->bank->getKey())->update(['logo_img' => 'bsf/logos/head.png']);
    // A request loads the facility afresh; the one set up above was loaded before the logo was.
    Filament::setTenant($this->bank->fresh());

    $page = Livewire::test(Reports::class)->instance();
    $meta = (fn (): array => $this->reportMeta())->call($page);

    expect($meta['headerName'])->toBe($this->bank->fresh()->full_name)
        ->and($meta['logo'])->toStartWith('data:image/png;base64,');
});

it('lets any staff of the facility read, and gives a blood station no collections (R7.8, R4.4)', function (): void {
    $this->actingAs($this->clerkUser, 'facility');

    expect(Reports::canAccess())->toBeTrue();
    Livewire::test(Reports::class)->assertOk()->assertSet('report', 'stock');
    expect(array_keys(Livewire::test(Reports::class)->instance()->reportOptions()))->toBe(['stock', 'collections', 'movement', 'discards', 'requests']);

    $this->actingAs($this->stationUser, 'facility');
    Filament::setTenant($this->station);

    $page = Livewire::test(Reports::class)->set('report', 'collections')->instance();

    expect(array_keys($page->reportOptions()))->toBe(['stock', 'movement', 'discards', 'requests'])
        ->and($page->selectedReport())->toBe('stock');
});

it('renders each report inside its native tab with dates in the section header, except stock', function (): void {
    $page = Livewire::test(Reports::class)->set('report', 'discards');
    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    $xpath = new DOMXPath($document);

    expect($xpath->query('//*[@role="tabpanel"]//*[@id="report-discards"]'))->toHaveCount(1)
        ->and($xpath->query('//*[@id="report-discards"]//header//input[@type="date"]'))->toHaveCount(2)
        ->and($xpath->query('//*[@id="report-stock"]'))->toHaveCount(0);

    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);

    $stock = Livewire::test(Reports::class)->set('report', 'discards')->set('report', 'stock')->assertOk()->assertSee('fi-fdw-details', false);

    $document = new DOMDocument;
    @$document->loadHTML($stock->html());
    $xpath = new DOMXPath($document);

    expect($xpath->query('//*[@id="report-stock"]//header//input[@type="date"]'))->toHaveCount(0)
        ->and($xpath->query('//*[@id="report-stock"]//dl[contains(@class, "fi-fdw-details")][contains(., "Units held")]'))->toHaveCount(1)
        ->and($stock->html())->toContain('fi-in-table-repeatable')
        ->and($xpath->query('//*[@id="report-stock"]//div[contains(concat(" ", normalize-space(@class), " "), " fi-wi-chart ")]'))->toHaveCount(1);
});

it('charts each range report using native table and chart panes', function (string $report, int $charts): void {
    $page = Livewire::test(Reports::class)->set('report', $report)
        ->assertSee('Report view')
        ->assertSee('Counts in the selected range.')
        ->assertSee('fi-wi-chart', false);

    $document = new DOMDocument;
    @$document->loadHTML($page->html());
    expect((new DOMXPath($document))->query('//div[contains(concat(" ", normalize-space(@class), " "), " fi-wi-chart ")]'))->toHaveCount($charts);
})->with(['collections' => ['collections', 2], 'movement' => ['movement', 4], 'discards' => ['discards', 2]]);

it('charts donations by place separately from units collected', function (): void {
    $drive = BloodDrive::factory()->hostedBy($this->bank)->create(['created_by' => $this->admin->getKey()]);
    DonationAttempt::factory()->count(3)->sequence(
        ['status' => DonationAttemptStatus::Donated, 'from_blood_drive_id' => null],
        ['status' => DonationAttemptStatus::Deferred, 'from_blood_drive_id' => null],
        ['status' => DonationAttemptStatus::DonorCancelled, 'from_blood_drive_id' => $drive->getKey()],
    )->create([
        'blood_bank_id' => $this->bank->getKey(),
        'created_by' => $this->admin->getKey(),
        'started_at' => '2026-10-10 08:00:00',
        'ended_at' => '2026-10-10 09:00:00',
    ]);

    $page = Livewire::test(Reports::class)->set('report', 'collections')
        ->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->assertSee('Started counts use the start date;')
        ->assertSee('Units collected');
    $component = collect($page->instance()->getSchema('content')->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof LivewireComponent && ($component->getData()['chartHeading'] ?? null) === 'Donations');
    $chart = Livewire::test(FacilityReportChartWidget::class, $component->getData());
    $data = $chart->instance()->getData();

    expect($chart->instance()->stacked)->toBeFalse()
        ->and($data['labels'])->toBe(['At the blood bank', 'At a blood drive'])
        ->and(array_column($data['datasets'], 'label'))->toBe(['Started', 'Donated', 'Deferred', 'Cancelled'])
        ->and(array_column($data['datasets'], 'data'))->toBe([[2, 1], [1, 0], [1, 0], [0, 1]]);
});

it('charts request measures separately with facility and range scoped counts', function (): void {
    T::request($this->bank, $this->admin)->update(['requested_at' => '2026-10-10', 'is_emergency' => true]);
    T::request($this->bank, $this->admin)->update(['requested_at' => '2026-09-10']);
    T::request($this->station, $this->stationUser->bsfStaffAccount)->update(['requested_at' => '2026-10-10']);

    $page = Livewire::test(Reports::class)->set('report', 'requests')
        ->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->assertSee('Measures overlap:')
        ->assertSee('Median time to fill')
        ->assertSee('Exact figures are in the summary above.')
        ->assertDontSee('Report view')
        ->assertDontSee('fi-in-table-repeatable', false)
        ->assertDontSee('Table tab');
    $component = collect($page->instance()->getSchema('content')->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof LivewireComponent && $component->getComponent() === FacilityReportChartWidget::class);
    $chart = Livewire::test(FacilityReportChartWidget::class, $component->getData());

    expect($chart->instance()->getData()['labels'])->toBe(['Requests made', 'Emergencies among those made', 'Filled', 'Cancelled', 'Made and still open'])
        ->and($chart->instance()->getData()['datasets'][0]['data'])->toBe([1, 1, 0, 0, 1]);

    $page->set('from', '2026-11-01')->set('to', '2026-11-30')
        ->assertSee('No counts to chart')
        ->assertSee('Exact figures are in the summary above.')
        ->assertDontSee('Table tab');
    $page->set('from', '2026-12-01')->assertDontSee('fi-wi-chart', false);
});

it('distinguishes component series and excludes matrix totals from facility charts', function (): void {
    $chart = Livewire::test(FacilityReportChartWidget::class, [
        'stacked' => true,
        'table' => [
            'columns' => ['Blood type', 'Whole blood', 'Packed RBC', 'Platelets', 'Fresh frozen plasma', 'Total'],
            'rows' => [['O+', 1, 2, 3, 4, 10], ['A+', 0, 1, 0, 0, 1]],
        ],
    ]);
    $data = $chart->instance()->getData();

    expect(array_column($data['datasets'], 'data'))->toBe([[1, 0], [2, 1], [3, 0], [4, 0]])
        ->and(array_unique(array_column($data['datasets'], 'backgroundColor')))->toHaveCount(4);
});

it('refuses a range over a year, and one that ends before it starts (R7.8)', function (): void {
    $page = Livewire::test(Reports::class)->set('report', 'discards');

    expect($page->set('from', '2025-10-01')->set('to', '2026-10-31')->instance()->rangeError())->not->toBeNull()
        ->and($page->set('from', '2026-10-31')->set('to', '2026-10-01')->instance()->rangeError())->not->toBeNull()
        ->and($page->set('from', '2025-11-01')->set('to', '2026-10-31')->instance()->rangeError())->toBeNull();
});

it('offers the print to an administrator only, and audits it with the report and range, never a read (R7.8)', function (): void {
    expect(printAudits())->toBe(0);

    $this->actingAs($this->clerkUser, 'facility');
    Livewire::test(Reports::class)->assertActionHidden('printReport');

    $this->actingAs($this->adminUser, 'facility');
    Livewire::test(Reports::class)
        ->set('report', 'discards')
        ->set('from', '2026-10-01')
        ->set('to', '2026-10-31')
        ->callAction('printReport')
        ->assertHasNoActionErrors();

    $audit = Audit::query()->whereHas('action', fn ($action) => $action->where('code', 'REPORT_PRINTED'))->sole();

    expect($audit->subject_type)->toBe('blood_service_facilities')
        ->and((int) $audit->subject_id)->toBe((int) $this->bank->bsf_id)
        ->and($audit->details)->toEqual(['report' => 'discards', 'from' => '2026-10-01', 'to' => '2026-10-31']);
});

it('offers a download to an administrator only, and audits it with the report, range and format (R7.8)', function (string $format): void {
    $downloads = fn () => Audit::query()->whereHas('action', fn ($action) => $action->where('code', 'REPORT_DOWNLOADED'));

    $this->actingAs($this->clerkUser, 'facility');
    Livewire::test(Reports::class)->assertActionHidden('download'.ucfirst($format));

    $this->actingAs($this->adminUser, 'facility');
    Livewire::test(Reports::class)
        ->set('report', 'discards')
        ->set('from', '2026-10-01')
        ->set('to', '2026-10-31')
        ->callAction('download'.ucfirst($format))
        ->assertHasNoActionErrors()
        ->assertFileDownloaded('discards-2026-10-01-to-2026-10-31-facility-'.$this->bank->bsf_id.'.'.$format);

    $audit = $downloads()->sole();

    expect($audit->subject_type)->toBe('blood_service_facilities')
        ->and((int) $audit->subject_id)->toBe((int) $this->bank->bsf_id)
        ->and($audit->details)->toEqual(['report' => 'discards', 'from' => '2026-10-01', 'to' => '2026-10-31', 'format' => $format]);
})->with(['pdf', 'csv']);

it('downloads nothing, and audits nothing, for a range that cannot be read (R7.8)', function (): void {
    Livewire::test(Reports::class)
        ->set('report', 'movement')
        ->set('from', '2024-01-01')
        ->set('to', '2026-10-31')
        ->callAction('downloadCsv')
        ->assertNoFileDownloaded();

    expect(Audit::query()->whereHas('action', fn ($action) => $action->where('code', 'REPORT_DOWNLOADED'))->count())->toBe(0);
});

it('prints nothing, and audits nothing, for a range that cannot be read (R7.8)', function (): void {
    Livewire::test(Reports::class)
        ->set('report', 'movement')
        ->set('from', '2024-01-01')
        ->set('to', '2026-10-31')
        ->callAction('printReport');

    expect(printAudits())->toBe(0);
});

it('shows no donor, serial number or reference on any report (R7.8)', function (string $report): void {
    $unit = T::unit($this->bank, $this->admin, BloodUnitStatus::Issued, ['donor_id' => T::donor(T::profile('Panganiban', 'Dolores'))->id]);
    DB::table('blood_unit_timeline')->insert([
        'blood_id' => $unit->serial_number, 'action' => BloodUnitAction::Issued->value, 'recorded_by' => $this->admin->getKey(),
        'bsf_verified_id_at_time' => $this->bank->getKey(), 'description' => 'Issued', 'occured_at' => now(), 'created_at' => now(),
    ]);
    $request = T::request($this->bank, $this->admin);

    Livewire::test(Reports::class)
        ->set('report', $report)
        ->set('from', now()->startOfMonth()->toDateString())
        ->set('to', now()->toDateString())
        ->assertOk()
        ->assertDontSee('PANGANIBAN')
        ->assertDontSee($unit->serial_number)
        ->assertDontSee($request->getKey());
})->with(['stock', 'collections', 'movement', 'discards', 'requests']);
