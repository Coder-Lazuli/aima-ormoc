<?php

namespace App\Console\Commands;

use App\Models\Audit;
use Illuminate\Console\Command;

class PurgeAuditRecords extends Command
{
    /**
     * R2.6 — Scheduled compliance job: anonymize audit rows older than 10 years.
     * Redacts identifying content in description/details while keeping the row
     * itself (actor, action, subject, timestamp).
     */
    protected $signature = 'audit:purge';

    protected $description = 'Anonymize audits rows older than 10 years (redact description and details)';

    public function handle(): int
    {
        $cutoff = now()->subYears(10);

        $count = Audit::query()
            ->where('created_at', '<=', $cutoff)
            ->where(fn ($q) => $q->whereNotNull('description')->orWhereNotNull('details'))
            ->update([
                'description' => null,
                'details' => null,
            ]);

        $this->info("Anonymized {$count} audit records older than {$cutoff->toDateString()}.");

        return Command::SUCCESS;
    }
}
