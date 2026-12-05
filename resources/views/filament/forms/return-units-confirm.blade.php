{{--
    The Return units button and its confirmation (Return units page). The window opens in the browser, from the units chosen in the
    box above (their state is held here, so nothing is sent to the server); only confirming submits the form. The button waits for a
    unit to be chosen (the selection tells it how many are).

    Variables:
      $labels   serial number => the unit's line, for every issued unit
      $request  who the units came back for: the patient, blood type and request
--}}
<div
    x-data="{
        chosen: 0,
        labels: @js($labels),
        units() {
            return $wire.data.units ?? [];
        },
        ask() {
            if (this.units().length === 0) return;

            $dispatch('open-modal', { id: 'confirm-return-units' });
        },
    }"
    x-on:unit-scanner-count.window="chosen = $event.detail"
    {{-- Asks again when it is drawn again, which would otherwise leave the button as if nothing was chosen. --}}
    x-init="$dispatch('unit-scanner-ask')"
    class="grid justify-items-start gap-2"
>
    <x-filament::button type="button" size="sm" x-bind:disabled="chosen === 0" x-on:click="ask()">Return units</x-filament::button>

    <x-filament::modal id="confirm-return-units" width="md">
        <x-slot name="heading">Return these units?</x-slot>
        <x-slot name="description">
            <span x-text="units().length + (units().length === 1 ? ' unit' : ' units')"></span>
            will go back to controlled storage, unopened, and their slots will be on site again for {{ $request }}.
        </x-slot>

        <ul class="list-disc ps-5 text-sm text-gray-950 dark:text-white">
            <template x-for="serial in units()" :key="serial">
                <li x-text="labels[serial]"></li>
            </template>
        </ul>

        <x-slot name="footerActions">
            <x-filament::button type="submit" size="sm" x-on:click="$dispatch('close-modal', { id: 'confirm-return-units' })">Return units</x-filament::button>
            <x-filament::button type="button" color="gray" size="sm" x-on:click="$dispatch('close-modal', { id: 'confirm-return-units' })">Cancel</x-filament::button>
        </x-slot>
    </x-filament::modal>
</div>
