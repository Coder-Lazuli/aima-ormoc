{{-- Manage units: Reset, beside Next in the wizard's footer. The unit selection tells it when the units differ from the saved ones. --}}
<span x-data="{ changed: false }" x-init="$dispatch('unit-scanner-ask')" x-on:unit-scanner-changed.window="changed = $event.detail">
    <x-filament::button type="button" color="gray" x-on:click="$dispatch('unit-scanner-reset')" x-bind:disabled="!changed">Reset</x-filament::button>
</span>
