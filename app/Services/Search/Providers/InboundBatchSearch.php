<?php

namespace App\Services\Search\Providers;

use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Models\BloodBatch;

/** R8.3 (drafted, B168): the batches the facility receives, the group of the Inbound batches list. */
class InboundBatchSearch extends BatchSearch
{
    public function label(): string
    {
        return 'Inbound batches';
    }

    protected function sends(): bool
    {
        return false;
    }

    protected function key(): string
    {
        return 'inbound_batches';
    }

    protected function canOpen(): bool
    {
        return InboundBatchResource::canViewAny();
    }

    protected function pageUrl(BloodBatch $batch): string
    {
        return InboundBatchResource::getUrl('view', ['record' => $batch]);
    }

    protected function listUrl(string $search): string
    {
        return InboundBatchResource::getUrl('index', ['search' => $search]);
    }
}
