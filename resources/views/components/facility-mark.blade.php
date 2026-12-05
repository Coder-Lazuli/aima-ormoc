@props(['name', 'initials', 'logoUrl' => null, 'withName' => true, 'size' => 'md'])

{{--
    B99: a facility as its mark, beside its name. The initials sit behind the logo, so a logo whose file will not load
    is dropped and the initials show, never a broken-image mark.
--}}
<span {{ $attributes->class(['inline-flex min-w-0 items-center gap-2 align-middle']) }}>
    @if (filled($logoUrl) || filled($initials))
    <span @class([
        'relative inline-grid shrink-0 place-items-center overflow-hidden rounded-lg bg-gray-100 font-semibold text-gray-700 ring-1 ring-gray-950/10 dark:bg-white/10 dark:text-gray-200 dark:ring-white/20',
        'size-6 text-[0.625rem]' => $size === 'sm',
        'size-9 text-xs' => $size === 'md',
        'size-12 text-sm' => $size === 'lg',
    ])>
        <span aria-hidden="true">{{ $initials }}</span>
        @if (filled($logoUrl))
            <img src="{{ $logoUrl }}" alt="" loading="lazy" onerror="this.remove()" class="absolute inset-0 size-full bg-white object-contain" />
        @endif
    </span>
    @endif
    @if ($withName)
        <span class="min-w-0 truncate">{{ $name }}</span>
    @endif
</span>
