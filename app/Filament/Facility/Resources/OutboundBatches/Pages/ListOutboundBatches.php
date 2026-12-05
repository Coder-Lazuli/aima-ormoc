<?php

namespace App\Filament\Facility\Resources\OutboundBatches\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Concerns\ReadsSearchFromAddress;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListOutboundBatches extends ListRecords
{
    use HasGroupedBreadcrumbs;
    use ReadsSearchFromAddress;

    protected static string $resource = OutboundBatchResource::class;

    protected static ?string $title = 'Outbound batches';

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $tab = fn (string $key, string $label): Tab => Tab::make($label)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn('status', array_map(fn ($status): string => $status->value, OutboundBatchResource::statusesOf($key))));

        return [
            'open' => $tab('open', 'Open'),
            'in-transit' => $tab('in-transit', 'In transit'),
            'closed' => $tab('closed', 'Closed'),
            'all' => Tab::make('All'),
        ];
    }

    /** Opens on the batches still being made up, where staff work. */
    public function getDefaultActiveTab(): string|int|null
    {
        return 'open';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createBatch')
                ->label('Create new batch')
                ->icon(Heroicon::OutlinedPlus)
                ->url(fn (): string => BatchResource::getUrl('create')),
        ];
    }
}
