{{--
    The Issue units button and its confirmation (Issue units page). The window opens in the browser, from the units chosen in the
    box above (their state is held here, so nothing is sent to the server); only confirming submits the form. The button waits for a
    unit to be chosen (the selection tells it how many are), and does not open the window while a unit with no compatible crossmatch is
    chosen and the emergency box is not ticked.

    Variables:
      $labels        serial number => the unit's line, for every linked unit
      $crossmatched  serial number => whether a compatible crossmatch is on file for this request
      $request       who the units leave for: the patient, blood type and request
--}}
<div
    x-data="{
        chosen: 0,
        message: '',
        labels: @js($labels),
        crossmatched: @js($crossmatched),
        units() {
            return $wire.data.units ?? [];
        },
        needsTick() {
            return this.units().some((serial) => !this.crossmatched[serial]);
        },
        ask() {
            if (this.units().length === 0) return;

            if (this.needsTick() && !$wire.data.emergency_crossmatch_skip) {
                this.message = 'Tick the emergency box to issue units that have no compatible crossmatch, or take them off.';
                return;
            }

            this.message = '';
            $dispatch('open-modal', { id: 'confirm-issue-units' });
        },
    }"
    x-on:unit-scanner-count.window="chosen = $event.detail"
    {{-- Asks again when it is drawn again, which would otherwise leave the button as if nothing was chosen. --}}
    x-init="$dispatch('unit-scanner-ask')"
    class="grid justify-items-start gap-2"
>
    <p role="alert" class="text-sm text-danger-600 dark:text-danger-400" x-show="message" x-text="message" x-cloak></p>

    <x-filament::button type="button" size="sm" x-bind:disabled="chosen === 0" x-on:click="ask()">Issue units</x-filament::button>

    <x-filament::modal id="confirm-issue-units" width="md">
        <x-slot name="heading">Issue these units?</x-slot>
        <x-slot name="description">
            <span x-text="units().length + (units().length === 1 ? ' unit' : ' units')"></span>
            will leave controlled storage for {{ $request }}.
        </x-slot>

        <ul class="list-disc ps-5 text-sm text-gray-950 dark:text-white">
            <template x-for="serial in units()" :key="serial">
                <li>
                    <span x-text="labels[serial]"></span>
                    <span class="text-gray-600 dark:text-gray-400" x-show="!crossmatched[serial]" x-cloak>· issued without a compatible crossmatch</span>
                </li>
            </template>
        </ul>

        <x-slot name="footerActions">
            <x-filament::button type="submit" size="sm" x-on:click="$dispatch('close-modal', { id: 'confirm-issue-units' })">Issue units</x-filament::button>
            <x-filament::button type="button" color="gray" size="sm" x-on:click="$dispatch('close-modal', { id: 'confirm-issue-units' })">Cancel</x-filament::button>
        </x-slot>
    </x-filament::modal>
</div>
