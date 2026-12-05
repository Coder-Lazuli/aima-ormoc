<?php

namespace App\Filament\Donor\Resources\OpenRequests\Pages;

use App\Filament\Donor\Pages\BloodRequestCard;
use App\Filament\Donor\Resources\OpenRequests\OpenRequestResource;
use App\Services\BloodRequests\DonorRequestRead;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmptyState;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Pagination\LengthAwarePaginator;

class ListOpenRequests extends ListRecords
{
    protected static string $resource = OpenRequestResource::class;

    protected static bool $shouldRegisterNavigation = true;

    /** For you stays the default so existing deep links and pagination do not change. */
    public string $requestTab = 'for-you';

    protected function getHeaderActions(): array
    {
        return [];
    }

    /** A page number from the other tab is not a page of this list. */
    public function updatedRequestTab(): void
    {
        $this->resetPage();
    }

    public function getSubheading(): ?string
    {
        if ($this->requestTab === 'all') {
            return 'Every published request from an active blood bank, whatever its blood type.';
        }

        $donor = Filament::auth()->user()?->donor()->first(['blood_type']);

        return $donor?->blood_type === null
            ? 'You have no blood type on file, so every published request is listed.'
            : 'Published requests matching your blood type.';
    }

    public function content(Schema $schema): Schema
    {
        $requests = app(DonorRequestRead::class);
        $page = $this->getPage('page');

        return $schema
            ->columns(1)
            ->components([
                Tabs::make('Requests')
                    ->livewireProperty('requestTab')
                    ->persistTabInQueryString('requests-tab')
                    ->columnSpanFull()
                    ->tabs([
                        'for-you' => Tab::make('For you')
                            ->schema($this->requestComponents($requests->feedFor(Filament::auth()->user(), 10, $page), false)),
                        'all' => Tab::make('All requests')
                            ->schema($this->requestComponents($requests->allFor(10, $page), true)),
                    ]),
            ])
            ->dense();
    }

    /**
     * @param  LengthAwarePaginator<int, array<string, mixed>>  $requests
     * @return array<int, Section|View>
     */
    private function requestComponents(LengthAwarePaginator $requests, bool $all): array
    {
        if ($requests->isEmpty()) {
            return [
                EmptyState::make($all ? 'No requests to show' : 'No open requests right now')
                    ->description($all
                        ? 'There are no published requests right now.'
                        : 'Published requests appear here as soon as a facility raises one for your blood type.')
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->contained(false),
            ];
        }

        $donor = Filament::auth()->user()?->donor()->first(['blood_type', 'rh_factor']);

        $components = array_map(
            function (array $request) use ($all, $donor): Section {
                $url = null;

                // A request for another blood type is not the donor's to open. The public card is aggregate-only.
                if ($all && $donor?->blood_type !== null
                    && ($request['blood_type'] !== $donor->blood_type || $request['rh_factor'] !== $donor->rh_factor)) {
                    $url = route('requests.progress', ['reference' => $request['reference']]);
                }

                return BloodRequestCard::make($request, $url)->contained();
            },
            $requests->items(),
        );

        if ($requests->hasPages()) {
            $components[] = View::make('filament.donor.partials.pagination')
                ->viewData(['paginator' => $requests])
                ->columnSpanFull();
        }

        return $components;
    }
}
