{{--
    Picking the blood request a donation or a unit is for: clipboard sheets in a grid on two tabs, Our Requests
    (with the patient) and Network Requests (with the facility, never a patient). Both tabs arrive with their
    first nine already loaded, so switching between them asks the server for nothing; "View more" adds six to a
    tab and the search box asks the server, debounced. The choice is held in the field's state and
    reaches the server with Next or Submit.

    Variables:
      $groups     ours / network: cards and the total in the group (only the ones the page offers)
      $only       the one group the page offers, or null for both: with one there are no tabs
      $signature  what the list is narrowed by; a new one starts the picker again
      $note       a line above the list, or null
      $keep       true when the page starts with a request chosen, which the picker then keeps
      A card may carry `blocked`, the reason it cannot be chosen: it is greyed out and says why.
--}}
@php
    $statePath = $getStatePath();
    $headings = ['ours' => 'Our Requests', 'network' => 'Network Requests'];
    $shown = ($only ?? null) ? [$only => $headings[$only]] : $headings;
@endphp


<div wire:key="request-picker-{{ md5($signature) }}" x-data="{
    state: $wire.$entangle(@js($statePath), @js(isset($isLive) && $isLive())),
    groups: @js($groups),
    tab: @js($only ?? 'ours'),
    query: '',
    error: '',
    searching: false,
    chosen: null,
    loading: { ours: false, network: false },
    timer: null,
    sequence: 0,
    init() {
        // A picker that starts again (a new donor or unit) holds no choice yet, unless the page started with one.
        if (! @js($keep ?? false)) this.state = null;

        // It opens on the tab that has something, ours first.
        if (this.groups.ours?.total === 0 && this.groups.network?.total > 0) {
            this.tab = 'network';
        }
    },
    search() {
        clearTimeout(this.timer);
        const mine = ++this.sequence;
        this.searching = true;
        this.error = '';

        this.timer = setTimeout(async () => {
            try {
                for (const group of Object.keys(this.groups)) {
                    const result = await $wire.openRequests(group, 0, this.query.trim());

                    // An older answer must not replace a newer one.
                    if (mine === this.sequence) {
                        this.groups[group] = result;
                    }
                }

                if (mine === this.sequence && this.groups[this.tab].total === 0 && Object.keys(this.groups).length > 1) {
                    const other = this.tab === 'ours' ? 'network' : 'ours';

                    if (this.groups[other]?.total > 0) {
                        this.tab = other;
                    }
                }
            } catch {
                if (mine === this.sequence) this.error = 'Search failed. Change the search to try again.';
            } finally {
                if (mine === this.sequence) this.searching = false;
            }
        }, 300);
    },
    async more(group) {
        this.loading[group] = true;
        this.error = '';
        try {
            const result = await $wire.openRequests(
                group,
                this.groups[group].cards.length,
                this.query.trim(),
            );

            this.groups[group].cards.push(...result.cards);
            this.groups[group].total = result.total;
        } catch {
            this.error = 'Could not load more. Use View more to try again.';
        } finally {
            this.loading[group] = false;
        }
    },
    choose(card) {
        if (card.current || card.blocked) return;

        this.state = card.id;
        this.chosen = card;
    },
    // The X of the chosen request takes the choice back.
    unchoose() {
        this.state = null;
        this.chosen = null;
    },
    // The components still needed, cut at 30 characters with the ending kept; the tooltip has all of it.
    needs(card) {
        const tail = ' still needed';
        const list = card.needs.endsWith(tail) ? card.needs.slice(0, -tail.length) : card.needs;

        return (list.length > 30 ? list.slice(0, 29).trimEnd() + '...' : list) + (list === card.needs ? '' : tail);
    },
}" class="fi-fo-field grid gap-4">
    <p role="status" class="text-sm text-gray-600 dark:text-gray-400" x-show="searching" x-cloak>Searching...</p>
    <p role="alert" class="text-sm text-danger-600 dark:text-danger-400" x-show="error" x-text="error" x-cloak></p>
    @if ($note)
        <p class="text-sm text-gray-600 dark:text-gray-400">{{ $note }}</p>
    @endif

    <div class="grid gap-4">
        <x-filament::input.wrapper>
            <x-filament::input type="search" x-model="query" x-on:input="search()"
                aria-label="Search by reference, patient or facility"
                placeholder="Search by reference, patient or facility" autocomplete="off" x-on:keydown.enter.prevent />
        </x-filament::input.wrapper>

        <p class="text-sm text-gray-600 dark:text-gray-400" x-show="chosen" x-cloak>
            Chosen: <strong x-text="chosen?.title"></strong>, <span x-text="chosen?.type"></span>
        </p>

        @if (count($shown) > 1)
        <x-filament::tabs role="tablist" label="Blood requests" contained="true">
            @foreach ($shown as $group => $heading)
                <x-filament::tabs.item role="tab" alpine-active="tab === '{{ $group }}'"
                    x-on:click="tab = '{{ $group }}'" ::aria-selected="tab === '{{ $group }}'">
                    {{ $heading }}
                    <x-slot name="badge">
                        <x-filament::badge color="gray" size="sm">
                            <span x-text="groups.{{ $group }}.total"></span>
                        </x-filament::badge>
                    </x-slot>
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>
        @endif

        @foreach ($shown as $group => $heading)
            <section class="grid gap-2" x-show="tab === '{{ $group }}'" x-cloak>
                <p class="text-sm text-gray-600 dark:text-gray-400"
                    x-show="groups.{{ $group }}.cards.length === 0 && !searching && !error" x-cloak>
                    No open request here{{ $group === 'ours' ? '' : ' that another facility has published' }}.
                </p>

                <div class="grid gap-x-4 gap-y-5 pt-3 sm:grid-cols-2 lg:grid-cols-3">
                    <template x-for="card in groups.{{ $group }}.cards" :key="card.id">
                        <x-request-clipboard x-on:click="choose(card)" ::disabled="!!card.current || !!card.blocked"
                            ::aria-pressed="String(state) === String(card.id)"
                            pressed="String(state) === String(card.id)" faded="!!card.current || !!card.blocked"
                            remove="unchoose()" removeLabel="'Take the chosen request out'">
                            <div class="flex flex-wrap items-center justify-center gap-2">
                                <x-filament::badge color="gray" class="px-3 py-1 text-xl font-bold text-gray-950! dark:text-white!" x-show="!card.emergency"><span x-text="card.type"></span></x-filament::badge>
                                <x-filament::badge color="danger" class="px-3 py-1 text-xl font-bold" x-show="card.emergency"><span x-text="card.type + ' Emergency'"></span></x-filament::badge>
                            </div>
                            <div class="flex flex-wrap items-center justify-center gap-2 text-center text-sm font-semibold text-gray-950 dark:text-white">
                                <span class="break-words" x-text="card.title"></span>
                                <x-filament::badge color="gray" x-show="card.current">Currently
                                    selected</x-filament::badge>
                            </div>
                            <div class="text-center text-sm font-medium text-danger-600 dark:text-danger-400" x-show="card.blocked" x-text="card.blocked" x-cloak></div>
                            <div class="text-center text-sm text-gray-600 dark:text-gray-400" x-text="needs(card)"
                                x-tooltip="{ content: card.needs, theme: $store.theme }"></div>
                            <x-slot:footer>
                                <span x-text="'Requested ' + card.requested + ' · '"></span><a class="underline hover:text-primary-600 dark:hover:text-primary-400"
                                    :href="card.url" target="_blank" rel="noopener" x-text="card.short"
                                    x-tooltip="{ content: String(card.id), theme: $store.theme }"></a><span
                                    x-text="card.ongoing > 0 ? ' · ' + card.ongoing + (card.ongoing === 1 ? ' donation ongoing' : ' donations ongoing') : ''"></span>
                            </x-slot:footer>
                        </x-request-clipboard>
                    </template>
                </div>

                <div class="flex justify-center" x-show="groups.{{ $group }}.cards.length < groups.{{ $group }}.total" x-cloak>
                    <x-filament::button type="button" color="gray" size="sm"
                        x-on:click="more('{{ $group }}')" x-bind:disabled="loading.{{ $group }}">
                        View more
                    </x-filament::button>
                </div>
            </section>
        @endforeach
    </div>
</div>
