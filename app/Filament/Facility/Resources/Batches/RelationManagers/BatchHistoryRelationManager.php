<?php

namespace App\Filament\Facility\Resources\Batches\RelationManagers;

use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\Concerns\TimelineRelationManager as BaseTimelineRelationManager;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Models\BatchHistoryEntry;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use App\Services\BloodUnits\BatchHistory;
use App\Support\ShortCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * R4.2.10, R7.5: a batch's history, as the History tab of its page, in the timeline the request's and a unit's histories use:
 * newest first, grouped by day, a card for each event. The batch's own events (made, units added or removed, handed to the
 * courier, returned, closed) sit beside what happened to each unit in it (added, released, moved, handed over, received,
 * declined), the unit named on the card and linked when this facility may open it. The sender reads all of it; the receiver
 * reads the batch's own events without names or notes (R7.4), which BatchHistory decides. Read-only. See the base class for why
 * this is a RelationManager.
 */
class BatchHistoryRelationManager extends BaseTimelineRelationManager
{
    protected static string $relationship = 'timeline';

    protected static ?string $title = 'History';

    /** The page that holds it has already checked the viewer may open the batch. */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return true;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    protected function getTableQuery(): Builder
    {
        return app(BatchHistory::class)->query($this->batch(), $this->forSender());
    }

    protected function emptyStateHeading(): string
    {
        return 'No batch events';
    }

    protected function emptyStateDescription(): string
    {
        return 'Nothing has happened to this batch yet.';
    }

    protected function cardTitle(object $record): string
    {
        /** @var BatchHistoryEntry $record */
        return app(BatchHistory::class)->label($record);
    }

    protected function cardContent(object $record): ?string
    {
        /** @var BatchHistoryEntry $record */
        $lines = array_filter([
            trim((string) $record->description),
            app(BatchHistory::class)->notes($this->batch(), $record, $this->forSender()),
        ]);

        return $lines === [] ? null : implode("\n", $lines);
    }

    protected function cardAuthor(object $record): ?string
    {
        /** @var BatchHistoryEntry $record */
        return app(BatchHistory::class)->author($this->batch(), $record, $this->forSender());
    }

    /** The unit an entry is about, named, and opened when it is this facility's again or its record of handing it over exists. */
    protected function cardLinks(object $record): array
    {
        /** @var BatchHistoryEntry $record */
        if ($record->kind !== 1 || $record->blood_id === null) {
            return [];
        }

        $label = 'Unit '.ShortCode::of((string) $record->blood_id);
        $unit = BloodUnit::query()->find($record->blood_id);

        if ($unit !== null && (int) $unit->kept_by_verified_bsf === (int) $this->batch()->from_verified_bsf_id) {
            return [['label' => $label, 'url' => BloodUnitResource::getUrl('view', ['record' => $unit])]];
        }

        $snapshot = BloodUnitCustodySnapshot::query()
            ->where('blood_id', $record->blood_id)
            ->where('bsf_verified_id', $this->batch()->from_verified_bsf_id)
            ->latest('released_at')
            ->first();

        return [['label' => $label, 'url' => $snapshot === null ? null : TransferredUnitResource::getUrl('view', ['record' => $snapshot])]];
    }

    private function forSender(): bool
    {
        return BatchResource::isOutbound($this->batch());
    }

    private function batch(): BloodBatch
    {
        /** @var BloodBatch $batch */
        $batch = $this->getOwnerRecord();

        return $batch;
    }
}
