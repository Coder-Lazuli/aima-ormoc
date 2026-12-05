<x-filament-panels::page>
    @php($cards = $this->cards())

    {{-- The blood type filter works on numbers already on the page: no request is made. --}}
    <div x-data="networkStock({
        type: @js($this->selectedType()),
        openFacility: @js($this->openedFacility()),
        highlight: @js($this->highlightedComponents()),
        highlightLabels: @js(collect($this->highlightedComponents())->map(fn(string $value): string => \App\Enums\BloodComponent::from($value)->getLabel())->all()),
        facilities: @js($cards->keyBy('id')->map(fn(array $card): array => ['name' => $card['name'], 'byType' => $card['byType'], 'contacts' => $card['contacts']])),
    })" class="contents">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-48">
                <x-filament::input.wrapper>
                    <x-filament::input.select x-model="type" aria-label="Blood type">
                        <option value="">All blood types</option>
                        @foreach ($this->bloodTypeOptions() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2 text-sm text-gray-500 dark:text-gray-400"
            x-show="highlight.length > 0" x-cloak>
            <span>Highlighting <strong x-text="highlightLabels.join(', ')"></strong> where a facility has units.</span>
            <x-filament::link :href="$this->getUrl()" :spa-mode="false">Clear</x-filament::link>
        </div>

        @if ($cards->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">No facility is active on the network yet.</p>
        @else
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                @foreach ($cards as $card)
                    <x-filament::section :has-content-el="false" wire:key="stock-{{ $card['id'] }}"
                        x-bind:class="{ 'ring-2 ring-primary-500 dark:ring-primary-400': anyMarked(facilities[{{ $card['id'] }}]
                                .byType) }">
                        <button type="button"
                            class="flex w-full cursor-pointer flex-col gap-4 rounded-xl p-4 text-left transition-colors hover:bg-gray-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 dark:hover:bg-white/5"
                            x-on:click="open({{ $card['id'] }})" aria-haspopup="dialog">
                            <span class="flex items-center gap-3">
                                @if ($card['logo'])
                                    <img src="{{ $card['logo'] }}" alt=""
                                        class="size-12 shrink-0 rounded-lg object-cover">
                                @else
                                    <span
                                        class="flex size-12 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-base font-semibold text-gray-600 dark:bg-gray-800 dark:text-gray-300"
                                        aria-hidden="true">{{ $card['initials'] }}</span>
                                @endif
                                <span>
                                    <span class="block text-base font-semibold">{{ $card['name'] }}</span>
                                    <span
                                        class="block text-sm text-gray-500 dark:text-gray-400">{{ $card['kind']->getLabel() }}{{ $card['own'] ? ' · Your facility' : '' }}</span>
                                </span>
                            </span>

                            <dl class="grid w-full grid-cols-2 gap-x-4 gap-y-2">
                                @foreach (\App\Enums\BloodComponent::cases() as $component)
                                    <div>
                                        <dt class="text-sm text-gray-500 dark:text-gray-400">
                                            {{ $component->getLabel() }}</dt>
                                        <dd class="text-base tabular-nums"
                                            x-text="total(facilities[{{ $card['id'] }}].byType, '{{ $component->value }}')"
                                            x-bind:class="totalClasses(facilities[{{ $card['id'] }}].byType,
                                                '{{ $component->value }}')">
                                            {{ collect($card['byType'])->sum(fn(array $row): int => $row[$component->value]) }}
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                        </button>
                    </x-filament::section>
                @endforeach
            </div>
        @endif

        {{-- Opens and fills on the page: the numbers and contacts are already here, so no request. --}}
        <x-filament::modal id="network-stock-details" slide-over width="2xl">
            <x-slot name="heading">
                <span x-text="current?.name"></span>
            </x-slot>

            <div class="grid gap-6" x-show="current !== null">
                <x-filament::section heading="Available units" heading-tag="h3" :contained="false" compact>
                    <div class="overflow-x-auto" tabindex="0" role="region"
                        aria-label="Available units by blood type and component">
                        {{ $this->stockDetails }}
                    </div>
                </x-filament::section>

                <x-filament::section heading="Contact" heading-tag="h3" :contained="false" compact>
                    <ul class="grid gap-3 text-sm" x-show="current?.contacts.length > 0">
                        <template x-for="contact in current?.contacts ?? []" :key="contact.contact">
                            <li class="flex items-center gap-3">
                                @foreach (\App\Enums\ContactKind::cases() as $kind)
                                    <span x-show="contact.kind === @js($kind->getLabel())"
                                        class="shrink-0 text-gray-400 dark:text-gray-500" role="img"
                                        aria-label="{{ $kind->getLabel() }}">
                                        <x-filament::icon :icon="$kind->getIcon()" class="size-5" />
                                    </span>
                                @endforeach
                                <span class="min-w-0 break-all" x-text="contact.contact"></span>
                            </li>
                        </template>
                    </ul>
                    <p class="text-sm text-gray-500 dark:text-gray-400" x-show="current?.contacts.length === 0">This
                        facility lists no contact.</p>
                </x-filament::section>
            </div>
        </x-filament::modal>
    </div>
</x-filament-panels::page>
