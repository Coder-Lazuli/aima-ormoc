<?php

namespace App\Filament\Donor\Resources\DonationVisits\Pages;

use App\Filament\Donor\Pages\DonorProfile\History;
use App\Filament\Donor\Pages\Home;
use App\Filament\Donor\Resources\DonationVisits\DonationVisitResource;
use App\Services\Donors\DonorSelfServiceRead;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Icon;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

class ViewDonationVisit extends ViewRecord
{
    protected static string $resource = DonationVisitResource::class;

    protected static ?string $title = 'Donation visit';

    /**
     * Cache only for this request. Dehydrate the locked route key instead of an
     * Eloquent model, whose hydration would discard the safe select and scope.
     */
    protected ?Model $resolvedVisit = null;

    public function getResourceBreadcrumbs(): array
    {
        return [History::getUrl(panel: 'donor') => 'History'];
    }

    public function mount(int|string $record): void
    {
        $this->record = $record;
        $this->authorizeAccess();
    }

    public function getRecord(): Model
    {
        return $this->resolvedVisit ??= $this->resolveRecord($this->record);
    }

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        if ($this->getRecord()->ended_at === null) {
            $this->redirect(Home::getUrl(panel: 'donor'));
            $this->skipRender();
        }
    }

    public function infolist(Schema $schema): Schema
    {
        if ($this->getRecord()->ended_at === null) {
            return $schema->components([]);
        }

        $visit = app(DonorSelfServiceRead::class)->visitFor(Filament::auth()->user(), (int) $this->getRecord()->getKey());
        abort_if($visit === null, 404);

        return $schema->columns(1)->components([
            Section::make('Visit details')
                ->afterHeader([
                    Icon::make(Heroicon::OutlinedInformationCircle)
                        ->color('gray')
                        ->tooltip('Clinical results and what happened to your blood are not shown here; ask facility staff.'),
                ])
                ->columns(2)->schema([
                    TextEntry::make('date')->state($visit['started_at'])->label('Date'),
                    TextEntry::make('facility')->state($visit['site_name'])->label('Facility'),
                    TextEntry::make('source')->state($visit['source'])->label('Source'),
                    TextEntry::make('outcome')->state($visit['status'])->label('Outcome')
                        ->badge()->color($visit['status_color'])->icon($visit['status_icon']),
                    TextEntry::make('started')->state($visit['started_time'])->label('Start time')->placeholder('Time not recorded'),
                    TextEntry::make('ended')->state($visit['ended_at'])->label('End time'),
                    TextEntry::make('duration')->state($visit['duration'])->label('Duration')->visible($visit['duration'] !== null),
                ]),
            Section::make('Visit timeline')->schema([
                View::make('filament.donor.partials.visit-timeline')->viewData(['timeline' => $visit['timeline']]),
            ]),
        ]);
    }
}
