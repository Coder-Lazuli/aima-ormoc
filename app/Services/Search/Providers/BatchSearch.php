<?php

namespace App\Services\Search\Providers;

use App\Models\BloodBatch;
use App\Models\BsfStaffAccount;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;
use Illuminate\Database\Eloquent\Builder;

/**
 * R8.3, R7.4 (drafted, B168): batches, by reference, by the request they are for, and by the other facility's name, in the two groups
 * the sidebar has. A facility finds a batch only as its sender (Outbound) or its receiver (Inbound), as the batch lists show it, and a
 * result opens that side's own page.
 */
abstract class BatchSearch implements SearchProvider
{
    /** True for the batches the facility sends, false for the ones it receives. */
    abstract protected function sends(): bool;

    abstract protected function key(): string;

    /** Whether the staff member may open this side's list. */
    abstract protected function canOpen(): bool;

    abstract protected function pageUrl(BloodBatch $batch): string;

    abstract protected function listUrl(string $search): string;

    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup
    {
        if (! $this->canOpen()) {
            return null;
        }

        $staff->loadMissing('bsfVerified');
        $facility = $this->sends() ? (int) $staff->bsf_verified_id : (int) $staff->bsfVerified?->bsf_id;

        $found = BloodBatch::query()
            ->with(['sender', 'destination'])
            ->where(fn (Builder $mine): Builder => $this->sends() ? $mine->from($facility) : $mine->to($facility))
            ->where(function (Builder $match) use ($term): void {
                $match->where('id', 'like', $term->startsWith())
                    ->orWhere('request_id', 'like', $term->startsWith())
                    // The other facility: the receiver of a batch this facility sends, the sender of one it receives.
                    ->orWhereHas($this->sends() ? 'destination' : 'sender', fn (Builder $other) => $this->named($other, $term));
            })
            ->orderByDesc('updated_at')
            ->limit($limit + 1)
            ->get();

        if ($found->isEmpty()) {
            return null;
        }

        return new SearchGroup(
            $this->key(),
            $this->label(),
            $found->take($limit)->map(fn (BloodBatch $batch): SearchResult => new SearchResult(
                'Batch '.$batch->reference(),
                $this->sends()
                    ? 'To '.$batch->destination?->display_name.' · '.$batch->stateLabel(forSender: true)
                    : 'From '.$batch->sender?->display_name.' · '.$batch->stateLabel(),
                $this->pageUrl($batch),
            ))->values()->all(),
            $found->count() > $limit ? $this->listUrl($term->raw) : null,
        );
    }

    /** A facility whose name has every word typed. */
    private function named(Builder $facility, SearchTerm $term): Builder
    {
        foreach ($term->words as $word) {
            $facility->where('display_name', 'like', $term->contains($word));
        }

        return $facility;
    }
}
