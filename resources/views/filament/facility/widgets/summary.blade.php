<x-filament-widgets::widget>
    <div wire:poll.30s.visible>
        <x-filament::section :heading="$heading" :description="$headingDescription">
            <x-slot name="afterHeader">
                {{ $this->viewMoreAction }}
            </x-slot>

            <dl class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($details as $detail)
                    <div class="flex items-baseline justify-between gap-4 py-3 first:pt-0 last:pb-0">
                        <dt class="text-sm text-gray-600 dark:text-gray-400">{{ $detail->getLabel() }}</dt>
                        <dd class="text-sm font-semibold tabular-nums">
                            <x-filament::link color="gray" :href="$detail->getUrl()" :aria-label="$detail->getLabel().': '.$detail->getFormattedValue()">
                                {{ $detail->getFormattedValue() }}
                            </x-filament::link>
                        </dd>
                    </div>
                @endforeach
            </dl>
        </x-filament::section>
    </div>
    <x-filament-actions::modals />
</x-filament-widgets::widget>
