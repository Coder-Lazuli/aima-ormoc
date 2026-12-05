<?php

namespace App\Actions;

use App\Models\Audit;

class ScrubAuditCopiesAction
{
    /**
     * R2.6 — Coupled scrub: redact the copied identifying content in audits
     * rows referencing the given subjects, independent of the row's age.
     * The row itself (actor, action, subject, timestamp) is retained; only
     * the description/details copies of the anonymized record are removed.
     *
     * A batch of ids is taken rather than a single one so the scheduled
     * donor-data:anonymize job can scrub every subject in one UPDATE.
     */
    public function handleMany(string $subjectType, array $subjectIds): int
    {
        if ($subjectIds === []) {
            return 0;
        }

        return Audit::query()
            ->where('subject_type', $subjectType)
            ->whereIn('subject_id', $subjectIds)
            ->where(fn ($q) => $q->whereNotNull('description')->orWhereNotNull('details'))
            ->update([
                'description' => null,
                'details' => null,
            ]);
    }
}
