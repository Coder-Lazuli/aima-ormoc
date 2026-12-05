<?php

namespace App\Filament\Facility\Resources\FacilityPersonnel\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\DomainLogs\DomainLogResource;
use App\Filament\Facility\Resources\FacilityPersonnel\FacilityPersonnelResource;
use App\Models\FacilityPersonnel;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * R3.8, R7.5: a listed person's own page. Who they are on the list, how many records name them, and the button that
 * opens the facility's domain log narrowed to what they did. The changes made to the list (edit, tie, merge, block,
 * unblock) are here as well as on the list.
 */
class ViewFacilityPersonnel extends ViewRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = FacilityPersonnelResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->name;
    }

    protected function getHeaderActions(): array
    {
        $resource = static::getResource();

        return [
            Action::make('domainLog')
                ->label('View domain log')
                ->icon(Heroicon::OutlinedQueueList)
                ->color('gray')
                ->visible(fn (): bool => DomainLogResource::canViewAny())
                ->url(fn (FacilityPersonnel $record): string => DomainLogResource::getUrl('index', ['filters' => ['personnel' => ['person' => $record->getKey()]]])),
            $this->showingChange($resource::editAction()),
            ActionGroup::make([
                $this->showingChange($resource::linkAction()),
                // The duplicate is deleted by a merge, so its page is gone: carry on at the person it was merged into.
                $resource::mergeAction()
                    ->successRedirectUrl(fn (array $data): string => $resource::getUrl('view', ['record' => $data['into']])),
                $this->showingChange($resource::blockAction()),
                $this->showingChange($resource::unblockAction()),
            ])
                ->label('More actions')
                ->icon(Heroicon::EllipsisVertical)
                ->iconButton()
                ->color('gray')
                ->tooltip('More actions'),
        ];
    }

    /** The change is made on a copy of the entry, so the page reads the entry again to show it. */
    private function showingChange(Action $action): Action
    {
        return $action->after(fn () => $this->getRecord()->refresh());
    }
}
