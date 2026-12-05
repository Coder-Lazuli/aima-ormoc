@php
    $statePath = $getStatePath();
    // In the wizard Enter means Next; anywhere else it submits the enclosing form.
    // Submitted on the next tick, so the value check() just wrote is synced before the request.
    $onEnter = ($submitOnEnter ?? false) ? '$nextTick(() => $el.closest(\'form\')?.requestSubmit())' : 'requestNextStep()';
@endphp

<div
    x-data="contactInput({
        state: $wire.$entangle(@js($statePath)),
    })"
    class="fi-fo-field"
>
    <div class="fi-fo-field-label-ctn"><label class="fi-fo-field-label"><span class="fi-fo-field-label-content">Contact<sup class="fi-fo-field-label-required-mark">*</sup></span></label></div>

    <x-filament::input.wrapper>
        <x-filament::input
            type="text"
            inputmode="email"
            autocomplete="off"
            placeholder="name@example.com or +63 912 345 6789"
            x-model="state"
            x-on:input="error = ''"
            x-on:blur="check()"
            x-on:keydown.enter.prevent="check(); if (! error) {{ $onEnter }}"
        />
    </x-filament::input.wrapper>

    <p x-show="error" x-cloak x-text="error" class="text-sm text-danger-600 dark:text-danger-400"></p>

    @if (filled($hint ?? null))
        <p x-show="!error" class="text-sm text-gray-500 dark:text-gray-400">{{ $hint }}</p>
    @endif

    @error($statePath)
        <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
    @enderror
</div>
