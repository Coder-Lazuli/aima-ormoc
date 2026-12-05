<?php

namespace App\Filament\Facility\Resources\InboundBatches\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListInboundBatches extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;

    protected static string $resource = InboundBatchResource::class;

    protected static ?string $title = 'Inbound batches';

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $tab = fn (string $key, string $label): Tab => Tab::make($label)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', array_map(fn ($status): string => $status->value, InboundBatchResource::statusesOf($key))));

        return [
            'coming' => $tab('coming', 'Coming')
                ->badge(InboundBatchResource::awaitingCount() ?: null)
                ->badgeColor('danger'),
            'closed' => $tab('closed', 'Closed'),
            'all' => Tab::make('All'),
        ];
    }

    /** Opens on the batches still to be received or turned down, where staff work. */
    public function getDefaultActiveTab(): string|int|null
    {
        return 'coming';
    }
}
