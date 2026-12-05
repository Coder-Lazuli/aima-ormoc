{{--
    The app administrator panel's header search (B168), for a signed-in app administrator. The same box as the facility panel's
    (filament.partials.search-box), over the people who hold an account and the facilities.
--}}
@if (\Filament\Facades\Filament::auth()->user()?->appAdminAccount !== null)
    @include('filament.partials.search-box', [
        'url' => route('filament.admin.search'),
        'hint' => 'Search people and facilities.',
        'icons' => \App\Services\Search\SearchIcons::admin(),
        'catalog' => \App\Services\Search\PanelCatalog::admin(),
    ])
@endif
