<?php

namespace App\Filament\Facility\Resources\DomainLogs\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\DomainLogs\DomainLogResource;
use App\Filament\Facility\Resources\DomainLogs\DomainLogTable;
use App\Filament\Facility\Resources\FacilityPersonnel\FacilityPersonnelResource;
use App\Models\FacilityPersonnel;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

class ListDomainLogs extends ListRecords
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = DomainLogResource::class;

    /** R3.8: the listed person whose log this is, when it was opened from their page; null for the whole log. */
    private function person(): ?FacilityPersonnel
    {
        return DomainLogTable::person($this->tableFilters['personnel']['person'] ?? null);
    }

    public function getHeading(): string|Htmlable
    {
        $person = $this->person();

        return $person === null ? parent::getHeading() : 'Domain log: '.$person->name;
    }

    /**
     * A BSF admin's domain log is read-only: no create, and the rows are a
     * projection over four append-only logs, so there is no row action either.
     * Opened for a person, the one button goes back to them.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToPerson')
                ->label(fn (): string => 'Back to '.($this->person()?->name ?? ''))
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->visible(fn (): bool => $this->person() !== null)
                ->url(fn (): ?string => ($person = $this->person()) === null ? null : FacilityPersonnelResource::pageOf($person)),
        ];
    }
}
