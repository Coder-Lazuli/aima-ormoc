{{-- The header's Scan button, before the notifications, for signed-in facility staff on a facility's pages only (B160). Plain markup: it only asks the window (universal-scan-modal) to open. --}}
@if (\Filament\Facades\Filament::getTenant() !== null && \Filament\Facades\Filament::auth()->user()?->bsfStaffAccount !== null)
    <x-filament::button
        type="button"
        color="gray"
        size="sm"
        icon="heroicon-o-qr-code"
        title="Scan a code. Press \ on any page to open it."
        x-data
        x-on:click="$dispatch('open-modal', { id: 'universal-scan' })"
    >
        Scan
    </x-filament::button>
@endif
