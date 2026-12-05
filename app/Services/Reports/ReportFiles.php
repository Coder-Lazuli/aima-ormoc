<?php

namespace App\Services\Reports;

use App\Support\ReportRange;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use League\Csv\Bom;
use League\Csv\EscapeFormula;
use League\Csv\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * R7.8, R7.9 - a report as a file: a PDF laid out like the print page, or a CSV of its tables. Both are made from the
 * same figures as the page, when asked, and streamed; nothing is stored. The file name carries no name of a person.
 *
 * `$meta` is the page's `reportMeta()`: owner, title, range, printedBy, printedAt, note, and the header's headerName,
 * headerPlace, headerLine and logo (ReportHeader). The PDF is headed with them, logo included; the CSV carries the same lines
 * as text, since a CSV cannot hold a picture.
 */
class ReportFiles
{
    private const FONT = 'DejaVu Sans';

    /**
     * A report's figures as plain tables, the one reading both files are written from.
     *
     * @param  array<string, mixed>  $figures
     * @return array{empty: bool, sections: list<array{title: string, columns: list<string>, rows: list<list<int|string>>, totals: list<int|string>|null}>}
     */
    public static function layout(array $figures): array
    {
        $summary = collect($figures['summary'] ?? [])
            ->map(fn (array $line): array => [$line['label'], $line['count']])
            ->all();

        if (array_key_exists('median_minutes', $figures)) {
            $summary[] = ['Median time to fill (minutes)', $figures['median_minutes'] ?? '—'];
        }

        $sections = [['title' => 'Summary', 'columns' => ['Figure', 'Count'], 'rows' => $summary, 'totals' => null]];

        if (! empty($figures['places'])) {
            $columns = ['started', 'donated', 'deferred', 'cancelled'];

            $sections[] = [
                'title' => 'Donations',
                'columns' => ['Where', 'Started', 'Donated', 'Deferred', 'Cancelled'],
                'rows' => collect($figures['places'])->map(fn (array $place): array => [$place['place'], ...array_map(fn (string $column): int => $place[$column], $columns)])->all(),
                'totals' => null,
            ];
        }

        foreach ($figures['tables'] ?? [] as $table) {
            $sections[] = ['title' => $table['title'], 'columns' => $table['columns'], 'rows' => $table['rows'], 'totals' => ! empty($table['totals']) ? $table['totals'] : null];
        }

        foreach ($figures['matrices'] ?? [] as $entry) {
            $matrix = $entry['matrix'];

            $sections[] = [
                'title' => $entry['title'].', by blood type and component',
                'columns' => ['Blood type', ...$matrix['columns'], 'Total'],
                'rows' => collect($matrix['rows'])->map(fn (array $row): array => [$row['label'], ...$row['cells'], $row['total']])->all(),
                'totals' => ['Total', ...$matrix['totals'], $matrix['total']],
            ];
        }

        return [
            'empty' => collect($figures['summary'] ?? [])->sum('count') === 0 && ($figures['median_minutes'] ?? null) === null,
            'sections' => $sections,
        ];
    }

    /**
     * The file's name: the report, the range (today, for a report as of now) and the facility's id or "system".
     */
    public static function fileName(string $report, string $scope, string $extension, ?string $from, ?string $to): string
    {
        $start = ReportRange::date($from);
        $end = ReportRange::date($to);

        $period = $start === null || $end === null
            ? now()->toDateString()
            : $start->toDateString().'-to-'.$end->toDateString();

        return "{$report}-{$period}-{$scope}.{$extension}";
    }

    /**
     * @param  array<string, string>  $meta
     * @param  array<string, mixed>  $figures
     */
    public function csv(array $meta, array $figures, string $fileName): StreamedResponse
    {
        $layout = self::layout($figures);

        $writer = Writer::createFromString();
        $writer->setOutputBOM(Bom::Utf8);
        $writer->setEndOfLine("\r\n");
        // A cell that starts like a formula is written as text, so a spreadsheet never runs it.
        $writer->addFormatter(new EscapeFormula);

        $writer->insertAll(self::csvHeader($meta));

        if ($layout['empty']) {
            $writer->insertAll([[], ['Nothing was recorded for this report in this range.']]);
        }

        foreach ($layout['sections'] as $section) {
            $writer->insertOne([]);
            $writer->insertOne([$section['title']]);
            $writer->insertOne($section['columns']);
            $writer->insertAll($section['rows']);

            if ($section['totals'] !== null) {
                $writer->insertOne($section['totals']);
            }
        }

        $content = $writer->toString();

        return response()->streamDownload(function () use ($content): void {
            echo $content;
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The rows a CSV starts with, laid out like the PDF's header: who the report is from (the same lines, as text: a CSV has no
     * place for a logo), then the report's details as labelled rows a spreadsheet shows in two columns, and the confidential
     * note. The details are `Label, value` rather than a sentence, so each reads as a cell.
     *
     * @param  array<string, string>  $meta
     * @return list<list<string>>
     */
    public static function csvHeader(array $meta): array
    {
        $rows = [[(string) ($meta['headerName'] ?? $meta['owner'])]];

        foreach (['headerPlace', 'headerLine'] as $line) {
            if (filled($meta[$line] ?? null)) {
                $rows[] = [(string) $meta[$line]];
            }
        }

        return [
            ...$rows,
            [],
            ['Report', $meta['title']],
            ['Period', $meta['range']],
            ['Downloaded by', $meta['printedBy']],
            ['Downloaded on', $meta['printedAt']],
            [],
            ['Confidential', $meta['note']],
        ];
    }

    /**
     * @param  array<string, string>  $meta
     * @param  array<string, mixed>  $figures
     */
    public function pdf(array $meta, array $figures, string $fileName): StreamedResponse
    {
        $cache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($cache);

        // Nothing here needs a remote file, a script or an image: the page is plain tables, so all three are off.
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $options->set('defaultFont', self::FONT);
        $options->set('chroot', resource_path('views/filament/reports'));
        $options->set('tempDir', $cache);
        $options->set('fontCache', $cache);

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4');
        $dompdf->loadHtml(view('filament.reports.pdf', ['meta' => $meta, 'layout' => self::layout($figures)])->render());
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $canvas->page_text(
            $canvas->get_width() - 110,
            $canvas->get_height() - 30,
            'Page {PAGE_NUM} of {PAGE_COUNT}',
            $dompdf->getFontMetrics()->getFont(self::FONT),
            8,
            [0.33, 0.33, 0.33],
        );

        $content = $dompdf->output();

        return response()->streamDownload(function () use ($content): void {
            echo $content;
        }, $fileName, ['Content-Type' => 'application/pdf']);
    }
}
