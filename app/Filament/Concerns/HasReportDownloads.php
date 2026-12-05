<?php

namespace App\Filament\Concerns;

use App\Services\Reports\ReportFiles;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * R7.8, R7.9: the Download report action of a Reports page, as a PDF or a CSV, offered to and allowed for the people who
 * may print. The page says who that is, what it audits and how its files are named; the file itself is `ReportFiles`.
 */
trait HasReportDownloads
{
    /** Whether the signed-in user may download (the same people who may print). */
    abstract public function canDownload(): bool;

    /**
     * The page's header data for a printed or downloaded report: owner, title, range, printedBy, printedAt, note.
     *
     * @return array<string, string>
     */
    abstract protected function reportMeta(): array;

    /** Audits one download: the report, its range and the format. */
    abstract protected function auditReportDownload(string $format): void;

    /** What the file name ends its description with: the facility's id, or "system". */
    abstract protected function reportFileScope(): string;

    protected function downloadReportAction(): ActionGroup
    {
        return ActionGroup::make([
            $this->downloadAction('downloadPdf', 'PDF', 'pdf'),
            $this->downloadAction('downloadCsv', 'CSV', 'csv'),
        ])
            ->label('Download report')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->button()
            ->visible(fn (): bool => $this->canDownload());
    }

    private function downloadAction(string $name, string $label, string $format): Action
    {
        return Action::make($name)
            ->label($label)
            ->rateLimit(10)
            ->action(function () use ($format): ?StreamedResponse {
                // The button is only offered to those who may; a crafted call is turned away here.
                abort_unless($this->canDownload(), 403);

                $error = $this->rangeError();
                $figures = $this->figures();

                if ($figures === null) {
                    Notification::make()->danger()->title('The report was not downloaded')->body($error)->send();

                    return null;
                }

                $this->auditReportDownload($format);

                $rangeless = $this->rangeless();
                $fileName = ReportFiles::fileName($this->selectedReport(), $this->reportFileScope(), $format, $rangeless ? null : $this->from, $rangeless ? null : $this->to);

                return $format === 'pdf'
                    ? app(ReportFiles::class)->pdf($this->reportMeta(), $figures, $fileName)
                    : app(ReportFiles::class)->csv($this->reportMeta(), $figures, $fileName);
            });
    }
}
