@php
    $statePath = $getStatePath();
@endphp

<div
    x-data="addressCascade({
        state: $wire.$entangle(@js($statePath)),
        provinces: @js($provinces),
        seed: @js($seed),
        url: @js(route('locations.province')),
    })"
    class="address-cascade grid grid-cols-1 gap-6 sm:grid-cols-2"
>
    <div class="fi-fo-field">
        <div class="fi-fo-field-label-ctn"><label class="fi-fo-field-label"><span class="fi-fo-field-label-content">Province<sup class="fi-fo-field-label-required-mark">*</sup></span></label></div>
        <x-filament::input.wrapper>
            <x-filament::input.select
                x-on:change="pickProvince($event.target.value, $event.target)"
            >
                <template x-for="name in provinces" :key="name">
                    <option :value="name" x-text="name" :selected="name === state?.province"></option>
                </template>
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </div>

    <div class="fi-fo-field">
        <div class="fi-fo-field-label-ctn"><label class="fi-fo-field-label"><span class="fi-fo-field-label-content">City/Municipality<sup class="fi-fo-field-label-required-mark">*</sup></span></label></div>
        <x-filament::input.wrapper>
            {{-- While the province's list is on its way, the only option says so. --}}
            <x-filament::input.select
                x-on:change="pickCity($event.target.value)"
                x-bind:disabled="loading"
            >
                <template x-for="name in (loading ? ['Loading...'] : cities)" :key="name">
                    <option :value="name" x-text="name" :selected="loading || name === state?.city"></option>
                </template>
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </div>

    <div class="fi-fo-field">
        <div class="fi-fo-field-label-ctn"><label class="fi-fo-field-label"><span class="fi-fo-field-label-content">Barangay<sup class="fi-fo-field-label-required-mark">*</sup></span></label></div>
        <x-filament::input.wrapper>
            <x-filament::input.select
                x-on:change="pickBarangay($event.target.value)"
                x-bind:disabled="loading"
            >
                <template x-for="name in (loading ? ['Loading...'] : barangays)" :key="name">
                    <option :value="name" x-text="name" :selected="loading || name === state?.barangay"></option>
                </template>
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </div>

    <p x-show="failed" x-cloak class="address-cascade-note col-span-full text-sm text-danger-600 dark:text-danger-400">
        The address list could not be loaded after several tries. Check your connection, then pick the province again to retry.
    </p>

    @error($statePath)
        <p class="address-cascade-note col-span-full text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
    @enderror
</div>
