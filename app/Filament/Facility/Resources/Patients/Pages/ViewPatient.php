<?php

namespace App\Filament\Facility\Resources\Patients\Pages;

use App\Filament\Concerns\HasGroupedBreadcrumbs;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\Pages\RecordCrossmatch;
use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Services\BloodUnits\CrossmatchPatientFinder;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * R5.6 (drafted, B166): a listed patient's own page: who they are, the requests that name them and the crossmatches recorded for them.
 * The changes made to the list (edit, merge, block, unblock) are here as well as on the list, and so is Record crossmatch (R4.2.5, B172).
 */
class ViewPatient extends ViewRecord
{
    use HasGroupedBreadcrumbs;

    protected static string $resource = PatientResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->recordCrossmatchAction(),
            $this->showingChange(PatientResource::editAction()),
            ActionGroup::make([
                // The duplicate is deleted by a merge, so its page is gone: carry on at the patient it was merged into.
                PatientResource::mergeAction()
                    ->successRedirectUrl(fn (array $data): string => PatientResource::getUrl('view', ['record' => $data['into']])),
                $this->showingChange(PatientResource::blockAction()),
                $this->showingChange(PatientResource::unblockAction()),
            ])
                ->label('More actions')
                ->icon(Heroicon::EllipsisVertical)
                ->iconButton()
                ->color('gray')
                ->tooltip('More actions'),
        ];
    }

    /**
     * R4.2.5 (drafted, B172): record a crossmatch from the patient's side. It opens the Record crossmatch wizard at once, with this patient
     * chosen: its first step is the unit (from a list or by scanning it, one only), then the result. Disabled, with the reason, when
     * nothing can be crossmatched for the patient (blocked, or no open request).
     */
    private function recordCrossmatchAction(): Action
    {
        $finder = app(CrossmatchPatientFinder::class);

        return Action::make('recordCrossmatch')
            ->label('Record crossmatch')
            ->icon(Heroicon::OutlinedBeaker)
            ->color('gray')
            ->visible(fn (): bool => BloodUnitResource::canViewAny() && Filament::auth()->user()?->bsfStaffAccount !== null)
            ->disabled(fn (): bool => $finder->patientBlocker($this->getRecord()) !== null)
            ->tooltip(fn (): ?string => $finder->patientBlocker($this->getRecord()))
            ->url(fn (): string => RecordCrossmatch::getUrl(['patient' => $this->getRecord()->getKey()]));
    }

    /** The change is made on a copy of the entry, so the page reads the entry again to show it. */
    private function showingChange(Action $action): Action
    {
        return $action->after(fn () => $this->getRecord()->refresh());
    }
}
