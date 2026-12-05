@php
    use Filament\Support\Icons\Heroicon;
    use function Filament\Support\generate_href_html;
@endphp

<x-filament-widgets::widget>
    <div @if (filled($pollingInterval)) wire:poll.{{ $pollingInterval }} @endif>
        <x-filament::section :heading="$heading">
            <nav class="flex flex-col" aria-label="Facility status">
                @foreach ($details as $detail)
                    <a {{ generate_href_html($detail->getUrl()) }} class="flex items-center justify-between gap-4 border-b border-gray-200 py-2 text-sm no-underline last:border-0 hover:no-underline focus-visible:rounded-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-500 dark:border-white/5 dark:focus-visible:outline-gray-400">
                        <span class="text-gray-500 dark:text-gray-400">{{ $detail->getLabel() }}</span>
                        <span class="inline-flex shrink-0 items-center gap-2 font-semibold text-gray-950 dark:text-white">
                            <span>{{ $detail->getFormattedValue() }}</span>
                            <x-filament::icon :icon="Heroicon::ChevronRight" class="size-5 text-gray-500 dark:text-gray-400" aria-hidden="true" />
                        </span>
                    </a>
                @endforeach
            </nav>
        </x-filament::section>
    </div>
</x-filament-widgets::widget>
