<?php

namespace App\Filament\Facility\Resources\InboundBatches\Pages;

use App\Actions\ReceiveBatchUnitsAction;
use App\Actions\RejectBatchUnitsAction;
use App\Enums\BsfStaffRole;
use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\Concerns\HasBatchPageLayout;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Models\BloodBatch;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * R4.2.10 (drafted, B149), slice 1b: one inbound batch, as the receiving facility may see it (R7.4). Any staff take the units
 * in by scanning them once a courier has the batch; an administrator may turn units down until then.
 */
class ViewInboundBatch extends ViewRecord
{
    use HasBatchPageLayout;
    use HasGroupedBreadcrumbs;

    protected static string $resource = InboundBatchResource::class;

    /** The list is Batches, not this resource's own (B150). */
    public function hasResourceBreadcrumbs(): bool
    {
        return false;
    }

    protected function parentBreadcrumbs(): ?array
    {
        return InboundBatchResource::crumbs();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Batch '.$this->getRecord()->reference();
    }

    /** Where the batch comes from, under its title. */
    public function getSubheading(): string
    {
        return 'From '.($this->getRecord()->sender?->display_name ?? 'a facility');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('receiveUnits')
                ->label('Receive units')
                ->icon(Heroicon::OutlinedQrCode)
                ->disabled(fn (BloodBatch $record): bool => ReceiveBatchUnitsAction::whyNot($record) !== null)
                ->tooltip(fn (BloodBatch $record): ?string => ReceiveBatchUnitsAction::whyNot($record))
                ->url(fn (BloodBatch $record): string => InboundBatchResource::getUrl('receive', ['record' => $record])),

            Action::make('rejectUnits')
                ->label('Turn units down')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->color('danger')
                // Only the facility's administrators, and only until a courier has the batch: disabled with the reason after (B92).
                ->visible(fn (): bool => $this->isAdministrator())
                ->disabled(fn (BloodBatch $record): bool => RejectBatchUnitsAction::whyNot($record) !== null)
                ->tooltip(fn (BloodBatch $record): ?string => RejectBatchUnitsAction::whyNot($record))
                ->url(fn (BloodBatch $record): string => InboundBatchResource::getUrl('turn-down', ['record' => $record])),
        ];
    }

    private function isAdministrator(): bool
    {
        return Filament::auth()->user()?->bsfStaffAccount?->role === BsfStaffRole::Administrator->value;
    }
}
