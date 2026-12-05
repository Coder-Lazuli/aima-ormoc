@props(['bloodType', 'isEmergency' => false])

<x-filament::badge :color="$isEmergency ? 'primary' : 'gray'"
    {{ $attributes->class(['min-h-14 min-w-14 lg:min-h-16 lg:min-w-16 shrink-0 rounded-2xl! p-2! text-center text-lg! lg:text-2xl! font-bold! leading-none! tracking-tight [&>.fi-badge-label-ctn]:self-center!']) }}>
    {{ $bloodType }}
</x-filament::badge>
