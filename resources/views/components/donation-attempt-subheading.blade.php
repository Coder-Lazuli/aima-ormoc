@props(['attempt'])

<span {{ $attributes->class(['inline-flex flex-wrap items-center gap-x-3 gap-y-2']) }}>
    <time datetime="{{ $attempt->started_at->toDateString() }}" class="whitespace-nowrap">
        {{ $attempt->started_at->format('M j, Y') }}
    </time>

    <x-filament::badge
        :color="$attempt->status->isOpen() ? 'gray' : $attempt->status->getColor()"
        :icon="$attempt->status->isOpen() ? null : $attempt->status->getIcon()"
    >
        {{ $attempt->status->getLabel() }}
    </x-filament::badge>
</span>
