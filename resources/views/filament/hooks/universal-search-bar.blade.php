{{--
    The facility panel's header search (B168), for signed-in facility staff on a facility's pages only. The / key focuses the box from
    any page where no field has the focus, typing asks the Search route (after a pause) and the answer is the groups of matches the
    staff member may see, each opening its page. The Scan window has its own button and the \ key.
--}}
@if (\Filament\Facades\Filament::getTenant() !== null && \Filament\Facades\Filament::auth()->user()?->bsfStaffAccount !== null)
    @include('filament.partials.search-box', [
        'url' => route('filament.facility.search', ['tenant' => \Filament\Facades\Filament::getTenant()]),
        'hint' => 'Search requests, units, batches, blood drives, facilities and people.',
        'icons' => \App\Services\Search\SearchIcons::facility(),
        'catalog' => \App\Services\Search\PanelCatalog::facility(),
    ])
@endif
