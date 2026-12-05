<?php

namespace App\Filament\Concerns;

use App\Support\ReportRange;
use Carbon\CarbonImmutable;

/**
 * R7.8, R7.9: what a Reports page has in common in both panels: the open report, its date range (the first of this month
 * to today unless changed) and the reading of both. A page names the reports it has and which of them take no range.
 */
trait HasReportRange
{
    public string $report = '';

    public ?string $from = null;

    public ?string $to = null;

    /**
     * The reports this page has, by key.
     *
     * @return array<string, string>
     */
    abstract public function reportOptions(): array;

    /** Livewire runs this on mount: the range starts as this month so far. */
    public function mountHasReportRange(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    /** The open report, as one the page has (an address or a crafted call cannot open another). */
    public function selectedReport(): string
    {
        $options = $this->reportOptions();

        return array_key_exists($this->report, $options) ? $this->report : (string) array_key_first($options);
    }

    /** Whether the open report is as of now and needs no range. */
    public function rangeless(): bool
    {
        return false;
    }

    /** Why the range cannot be read, or null when it can. */
    public function rangeError(): ?string
    {
        return $this->rangeless() ? null : ReportRange::error($this->from, $this->to);
    }

    public function rangeLabel(): string
    {
        return ReportRange::label($this->from, $this->to);
    }

    protected function rangeFrom(): CarbonImmutable
    {
        return ReportRange::date($this->from) ?? CarbonImmutable::today();
    }

    protected function rangeTo(): CarbonImmutable
    {
        return ReportRange::date($this->to) ?? CarbonImmutable::today();
    }
}
