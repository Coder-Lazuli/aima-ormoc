<?php

namespace App\Services\Search\Providers;

use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\BloodBatch;

/** R8.3 (drafted, B168): the batches the facility sends, the group of the Outbound batches list. */
class OutboundBatchSearch extends BatchSearch
{
    public function label(): string
    {
        return 'Outbound batches';
    }

    protected function sends(): bool
    {
        return true;
    }

    protected function key(): string
    {
        return 'outbound_batches';
    }

    protected function canOpen(): bool
    {
        return OutboundBatchResource::canViewAny();
    }

    protected function pageUrl(BloodBatch $batch): string
    {
        return OutboundBatchResource::getUrl('view', ['record' => $batch]);
    }

    protected function listUrl(string $search): string
    {
        return OutboundBatchResource::getUrl('index', ['search' => $search]);
    }
}
