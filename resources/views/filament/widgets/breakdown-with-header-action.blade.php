<x-filament-widgets::widget>
    <div @if (filled($pollingInterval)) wire:poll.{{ $pollingInterval }} @endif>
        <x-filament::section :heading="$heading" :description="$headingDescription">
            <x-slot name="afterHeader">
                {{ $this->viewMoreAction }}
            </x-slot>

            <div class="flex flex-col gap-4" aria-label="Breakdown">
                @foreach ($items as $item)
                    <div class="flex flex-col gap-2">
                        <div class="flex items-center justify-between gap-4 text-sm">
                            <span class="text-gray-500 dark:text-gray-400">{{ $item->getLabel() }}</span>
                            <span class="inline-flex shrink-0 items-baseline gap-2 tabular-nums">
                                <span class="font-semibold text-gray-950 dark:text-white">{{ $item->getFormattedValue() }}</span>
                                @if ($item->getFormattedPercentage($total) !== null)
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ $item->getFormattedPercentage($total) }}</span>
                                @endif
                            </span>
                        </div>
                        @if ($showBars)
                            <progress
                                @class([
                                    'block h-1.5 w-full overflow-hidden rounded-full appearance-none [&::-webkit-progress-bar]:rounded-full [&::-webkit-progress-bar]:bg-gray-100 dark:[&::-webkit-progress-bar]:bg-white/5 [&::-webkit-progress-value]:rounded-full [&::-moz-progress-bar]:rounded-full',
                                    '[&::-webkit-progress-value]:bg-primary-500 [&::-moz-progress-bar]:bg-primary-500' => $item->getColor() === 'primary',
                                    '[&::-webkit-progress-value]:bg-gray-400 [&::-moz-progress-bar]:bg-gray-400' => $item->getColor() !== 'primary',
                                ])
                                value="{{ $item->getBarWidth($total) }}"
                                max="100"
                                aria-hidden="true"
                            ></progress>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    </div>
    <x-filament-actions::modals />
</x-filament-widgets::widget>
