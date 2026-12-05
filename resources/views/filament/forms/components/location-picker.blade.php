@php
    $isDisabled = $isDisabled();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        wire:ignore
        x-data="locationPicker({
            wire: $wire,
            key: @js($field->getKey()),
            latPath: @js($getStatePath()),
            lngPath: @js($field->getLongitudeStatePath()),
            addrPath: @js($field->getAddressStatePath()),
            namePath: @js($field->getNameStatePath()),
            center: [{{ $field->getDefaultLatitude() }}, {{ $field->getDefaultLongitude() }}],
            leafletJs: @js(asset('vendor/leaflet/leaflet.js')),
            leafletCss: @js(asset('vendor/leaflet/leaflet.css')),
            imagePath: @js(asset('vendor/leaflet/images').'/'),
            disabled: @js($isDisabled),
        })"
        class="flex flex-col gap-3"
    >
        @unless ($isDisabled)
            {{-- The results are an overlay under the search box (a dropdown over the map), not a block that pushes the map down.
                 Inline styles, and Filament's own dropdown classes for the surface, so no new stylesheet class is needed. --}}
            <div
                style="position: relative;"
                x-on:click.outside="results = []"
                x-on:keydown.escape="results = []"
            >
            <div class="flex items-start gap-2">
                <div class="min-w-0 flex-1">
                    <x-filament::input.wrapper>
                        <x-filament::input
                            type="text"
                            x-model="query"
                            x-on:keydown.enter.prevent="search()"
                            placeholder="Search a hospital, landmark or address, then press Enter"
                        />
                    </x-filament::input.wrapper>
                </div>

                {{-- Shows Searching… for a search and for the
                     address lookup after a map click, so the click visibly does something. --}}
                <x-filament::button
                    type="button"
                    color="gray"
                    x-on:click="search()"
                    x-bind:disabled="busy"
                >
                    <span x-show="!busy">Search</span>
                    <span x-show="busy" x-cloak>Searching…</span>
                </x-filament::button>
            </div>

            <ul
                data-picker-results
                x-show="results.length > 0"
                x-cloak
                class="fi-dropdown-panel fi-dropdown-list m-0 list-none"
                style="left: 0; top: 100%; margin-top: 0.25rem; width: 100%; max-width: 100% !important; max-height: 16rem; overflow-y: auto;"
            >
                <template x-for="result in results" :key="result.label">
                    <li>
                        <button
                            type="button"
                            x-on:click="choose(result)"
                            class="fi-dropdown-list-item"
                            style="text-align: left;"
                        >
                            <span class="fi-dropdown-list-item-label" x-text="result.label"></span>
                        </button>
                    </li>
                </template>
            </ul>
            </div>
        @endunless

        {{-- Shown when the pin moves but the address is staff's own: ask, never overwrite. --}}
        <div x-show="askUpdate" x-cloak class="flex flex-wrap items-center gap-2 text-sm">
            <span>Update the address for the new pin?</span>
            <x-filament::button type="button" size="xs" x-on:click="confirmUpdate()" x-bind:disabled="busy">Update address</x-filament::button>
            <x-filament::button type="button" size="xs" color="gray" x-on:click="keepAddress()">Keep current</x-filament::button>
        </div>

        <p x-show="notice" x-cloak x-text="notice" class="text-sm text-amber-600 dark:text-amber-400"></p>

        <div
            x-ref="map"
            class="z-0 h-80 w-full rounded-lg border border-[rgb(128_128_128/0.35)]"
        ></div>

        <p class="text-[0.8125rem] opacity-75">
            @unless ($isDisabled)
                Click the map or drag the pin to set the exact position.
            @endunless
            <span x-show="lat !== null && lng !== null" x-cloak>
                Pin: <span x-text="lat"></span>, <span x-text="lng"></span>
            </span>
            <span x-show="lat === null || lng === null">No pin placed yet.</span>
        </p>
    </div>
</x-dynamic-component>
