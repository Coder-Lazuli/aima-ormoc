<x-filament-widgets::widget>
    <x-filament::section :heading="$heading" :description="$headingDescription" compact>
        <x-slot name="afterHeader">
            <x-filament::icon-button
                :href="\App\Filament\Donor\Pages\DonorProfile\Overview::getUrl(panel: 'donor')"
                :icon="\Filament\Support\Icons\Heroicon::ChevronRight"
                label="View donor overview"
                tag="a"
                color="gray"
            />
        </x-slot>

        <div @if (filled($pollingInterval)) wire:poll.{{ $pollingInterval }} @endif>
            @if ($hasData)
                <dl class="fi-fdw-details">
                    @foreach ($details as $detail)
                        <div class="fi-fdw-details__row">
                            <dt class="fi-fdw-details__label">{{ $detail->getLabel() }}</dt>
                            <dd class="fi-fdw-details__value">{{ $detail->getFormattedValue() }}</dd>
                        </div>
                    @endforeach
                </dl>
            @else
                <x-filament::empty-state
                    :heading="$emptyStateHeading"
                    :description="$emptyStateDescription"
                    :icon="$emptyStateIcon"
                    icon-color="gray"
                    :contained="false"
                    compact
                />
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
