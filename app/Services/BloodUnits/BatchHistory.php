<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodBatchAction;
use App\Enums\BloodUnitAction;
use App\Models\BatchHistoryEntry;
use App\Models\BloodBatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * R4.2.10, R7.5: a batch's history as its page reads it, newest first: the batch's own events together with the entries of its
 * units that name it, as one list a history table groups by day and pages (BatchHistoryEntry). Written for the sending facility,
 * whose units these are. The receiving facility reads only the batch's own events, with their times, and no unit entries (they
 * are the sender's), no names and no notes (R7.4).
 */
class BatchHistory
{
    /**
     * The history's entries, as a query: the batch's own events and, for its sender, the entries of its units that name the batch.
     * A voided unit entry is not part of the history.
     *
     * @return Builder<BatchHistoryEntry>
     */
    public function query(BloodBatch $batch, bool $forSender): Builder
    {
        $columns = 'occured_at, action, description, notes, recorded_by';

        $entries = DB::table('blood_batch_timeline')
            ->selectRaw("concat('b', id) as uid, 0 as kind, id as source_id, {$columns}, null as blood_id")
            ->where('blood_batch_id', $batch->getKey());

        if ($forSender) {
            $entries->unionAll(DB::table('blood_unit_timeline')
                ->selectRaw("concat('u', id) as uid, 1 as kind, id as source_id, {$columns}, blood_id")
                ->where('batch_id', $batch->getKey())
                ->whereNull('voided_at'));
        }

        return BatchHistoryEntry::query()
            ->fromSub($entries, 'batch_history')
            ->with('recordedBy.user')
            ->orderByDesc('occured_at')
            ->orderBy('kind')
            ->orderByDesc('source_id');
    }

    /** What the entry is called: the batch's event, or the unit's. */
    public function label(BatchHistoryEntry $entry): string
    {
        return ($entry->kind === 0 ? BloodBatchAction::tryFrom($entry->action) : BloodUnitAction::tryFrom($entry->action))?->getLabel()
            ?? $entry->action;
    }

    /**
     * R7.4: an entry written by the other facility's staff (the receiver taking a unit in or turning it down) is shown to the
     * sender without who wrote it or what they noted: those are the receiver's own record.
     */
    private function theirs(BloodBatch $batch, BatchHistoryEntry $entry): bool
    {
        $staff = $entry->recordedBy;

        return $staff !== null && (int) $staff->bsf_verified_id !== (int) $batch->from_verified_bsf_id;
    }

    /** Who wrote the entry, for the sender, unless it is the receiver's own record; never for the receiver. */
    public function author(BloodBatch $batch, BatchHistoryEntry $entry, bool $forSender): ?string
    {
        return ! $forSender || $this->theirs($batch, $entry) ? null : $entry->recordedBy?->user?->name;
    }

    /** What the writer noted, on the same terms as who wrote it. */
    public function notes(BloodBatch $batch, BatchHistoryEntry $entry, bool $forSender): ?string
    {
        if (! $forSender || $this->theirs($batch, $entry)) {
            return null;
        }

        $notes = trim((string) $entry->notes);

        return $notes === '' ? null : $notes;
    }
}
