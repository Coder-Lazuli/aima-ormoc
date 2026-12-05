<?php

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Services\Reports\FacilityReports;
use App\Services\Reports\ReportFiles;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.8, R7.9 - a report as a file. The CSV holds the report's own figures and nothing that names a person, a spreadsheet
| never runs a cell, and the PDF is a PDF.
*/

function fileMeta(): array
{
    return ['owner' => 'Ormoc Blood Bank', 'title' => 'Discards', 'range' => 'Oct 1, 2026 to Oct 31, 2026', 'printedBy' => 'Head Bank', 'printedAt' => 'Nov 3, 2026 9:00 AM', 'note' => 'Keep it locked.'];
}

function bodyOf(StreamedResponse $response): string
{
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

it('writes the report\'s own figures, and no donor, serial number or reference, in every facility report (R7.8)', function (): void {
    T::seedReferenceData();
    $bank = T::facility('Ormoc Blood Bank');
    $admin = T::staff(T::user(T::profile('Head', 'Bank')), $bank, 'ADMINISTRATOR');
    $unit = T::unit($bank, $admin, BloodUnitStatus::Issued, ['donor_id' => T::donor(T::profile('Panganiban', 'Dolores'))->id]);
    DB::table('blood_unit_timeline')->insert([
        'blood_id' => $unit->serial_number, 'action' => BloodUnitAction::Issued->value, 'recorded_by' => $admin->getKey(),
        'bsf_verified_id_at_time' => $bank->getKey(), 'description' => 'Issued', 'occured_at' => now(), 'created_at' => now(),
    ]);
    $request = T::request($bank, $admin);

    $reports = app(FacilityReports::class);
    $from = now()->startOfMonth();
    $to = now();

    foreach ([$reports->stock($bank), $reports->collections($bank, $from, $to), $reports->movement($bank, $from, $to), $reports->discards($bank, $from, $to), $reports->requests($bank, $from, $to)] as $figures) {
        $csv = bodyOf(app(ReportFiles::class)->csv(fileMeta(), $figures, 'report.csv'));

        expect($csv)->toContain('Summary')
            ->not->toContain('PANGANIBAN')
            ->not->toContain($unit->serial_number)
            ->not->toContain((string) $request->getKey());
    }
});

it('stacks the summary and the tables of a report, with their totals (R7.8)', function (): void {
    $figures = [
        'summary' => [['label' => 'Units issued', 'count' => 4]],
        'tables' => [['title' => 'By cause', 'columns' => ['Cause', 'Units'], 'rows' => [['Expired', 1], ['Staff', 2]], 'totals' => ['Total', 3]]],
    ];

    $csv = bodyOf(app(ReportFiles::class)->csv(fileMeta(), $figures, 'report.csv'));

    expect($csv)->toContain("Summary\r\nFigure,Count\r\n\"Units issued\",4")
        ->toContain("\"By cause\"\r\nCause,Units\r\nExpired,1\r\nStaff,2\r\nTotal,3");
});

it('starts the app administrator\'s CSV with the system\'s name and "App administration", and names no facility (R7.9)', function (): void {
    $meta = ['owner' => 'App administration', 'headerName' => 'Aima Ormoc', 'headerLine' => 'App administration'] + fileMeta();

    expect(array_slice(ReportFiles::csvHeader($meta), 0, 3))->toBe([['Aima Ormoc'], ['App administration'], []]);
});

it('writes a header line that starts like a formula as text too (R7.8)', function (): void {
    $csv = bodyOf(app(ReportFiles::class)->csv(fileMeta() + ['headerName' => '=HYPERLINK("http://example.test")'], ['summary' => [['label' => 'Units issued', 'count' => 4]]], 'report.csv'));

    expect($csv)->not->toContain("\r\n=HYPERLINK")->not->toContain("\n=HYPERLINK")->toContain("'=HYPERLINK");
});
it('writes a cell that starts like a formula as text, so a spreadsheet never runs it (R7.8)', function (): void {
    $figures = ['summary' => [['label' => '=HYPERLINK("http://example.test")', 'count' => 1]]];

    $csv = bodyOf(app(ReportFiles::class)->csv(fileMeta(), $figures, 'report.csv'));

    expect($csv)->not->toContain(',=HYPERLINK')->not->toContain("\r\n=HYPERLINK")->toContain("'=HYPERLINK");
});

it('makes a PDF from the same figures (R7.8)', function (): void {
    $figures = ['summary' => [['label' => 'Units issued', 'count' => 4]]];

    expect(bodyOf(app(ReportFiles::class)->pdf(fileMeta(), $figures, 'report.pdf')))->toStartWith('%PDF');
});

it('names a file by report, range and facility id, never by a name (R7.8)', function (): void {
    expect(ReportFiles::fileName('discards', 'facility-12', 'csv', '2026-10-01', '2026-10-31'))->toBe('discards-2026-10-01-to-2026-10-31-facility-12.csv')
        ->and(ReportFiles::fileName('stock', 'facility-12', 'pdf', null, null))->toBe('stock-'.now()->toDateString().'-facility-12.pdf');
});
