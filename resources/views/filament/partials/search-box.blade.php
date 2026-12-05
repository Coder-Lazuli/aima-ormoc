{{--
    The header search box and its results panel (B168), shared by the facility and the app administrator panels. Plain Alpine
    (public/js/app/universal-search.js), not a Livewire component. Variables: $url, the Search route; $hint, what it covers;
    $icons, group key => the sidebar icon of what the group finds; $catalog, the panel's pages and actions (PanelCatalog), which the
    script matches itself, at once, while the server is asked for the rest. The icons are drawn here once, and the script copies the
    one a key names, so no markup ever comes from a search answer.
--}}
<div x-data="universalSearch({ url: @js($url), catalog: @js($catalog['entries']) })" x-on:keydown.window="shortcut($event)" x-on:click.outside="close()"
    class="relative lg:absolute lg:start-1/2 lg:-translate-x-1/2 rtl:lg:translate-x-1/2">
    <x-filament::input.wrapper inline-prefix prefix-icon="heroicon-m-magnifying-glass"
        class="w-40 sm:w-64 lg:w-80 xl:w-[26rem] 2xl:w-[32rem]">
        <x-filament::input type="search" x-model="q" x-ref="box" x-on:input="typed()" x-on:input.debounce.250ms="ask()"
            x-on:focus="if (groups.length > 0 || message !== '') present()" x-on:keydown.arrow-down.prevent="move(1)"
            x-on:keydown.arrow-up.prevent="move(-1)" x-on:keydown.enter.prevent="enter()"
            x-on:keydown.escape.prevent="leave()" aria-label="Search" placeholder="Search (press /)"
            title="{{ $hint }} Press / on any page to start, Esc to leave." maxlength="100" autocomplete="off"
            autocapitalize="off" spellcheck="false" />
    </x-filament::input.wrapper>

    <div hidden x-ref="icons" aria-hidden="true">
        @foreach ([...$icons, ...$catalog['icons']] as $key => $icon)
            <span data-icon="{{ $key }}"><x-filament::icon :icon="$icon" class="h-5 w-5" /></span>
        @endforeach
    </div>

    <div x-show="open" x-cloak x-transition.opacity.duration.100ms
        class="fixed inset-x-2 top-16 z-50 flex max-h-[70vh] overflow-hidden rounded-xl bg-white shadow-xl ring-1 ring-gray-950/5 lg:absolute lg:inset-x-auto lg:start-1/2 lg:top-full lg:mt-2 lg:w-[min(56rem,92vw)] lg:-translate-x-1/2 rtl:lg:translate-x-1/2 dark:bg-gray-900 dark:ring-white/10"
        role="listbox" aria-label="Search results">
        {{-- The groups that found something, one click to each. Shown from two groups, and from a medium screen. --}}
        <nav x-show="groups.length > 1" aria-label="Result groups"
            class="hidden w-52 shrink-0 overflow-y-auto border-e border-gray-950/5 p-3 md:block dark:border-white/10">
            <template x-for="group in groups" :key="group.key">
                <button type="button" tabindex="-1" x-on:mousedown.prevent x-on:click="jump(group.key)"
                    class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-start text-sm transition"
                    x-bind:class="current === group.key ? 'bg-primary-50 font-medium text-primary-600 dark:bg-white/5 dark:text-primary-400' : 'text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5'">
                    <span class="h-5 w-5 shrink-0" x-html="icon(group.key)"></span>
                    <span class="truncate" x-text="group.label"></span>
                </button>
            </template>
        </nav>

        <div x-ref="scroller" x-on:scroll.passive="spy()" x-bind:aria-busy="waiting" class="min-w-0 flex-1 overflow-y-auto p-4">
            <p class="text-sm text-gray-500 dark:text-gray-400" x-show="message && !waiting" x-text="message"></p>

            <template x-for="group in groups" :key="group.key">
                <section x-bind:data-group="group.key" class="mb-5 last:mb-0">
                    <div class="mb-2 flex items-baseline justify-between gap-3">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white" x-text="group.label"></h3>
                        <a x-show="group.see_all" x-bind:href="group.see_all" x-on:click.prevent="go(group.see_all)"
                            class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">Show more</a>
                    </div>

                    <div class="space-y-2">
                        <template x-for="result in group.results" :key="result.index">
                            <a x-bind:href="result.url" x-on:click.prevent="go(result.url)"
                                x-on:mouseenter="mark(result.index)" x-bind:data-index="result.index" role="option"
                                x-bind:aria-selected="result.index === active"
                                class="flex items-center gap-3 rounded-lg border p-3 transition"
                                x-bind:class="result.index === active ? 'border-primary-500 bg-primary-50/50 ring-1 ring-primary-500 dark:bg-white/5' : 'border-gray-200 hover:border-gray-300 dark:border-white/10 dark:hover:border-white/20'">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-md bg-primary-50 text-primary-600 dark:bg-white/5 dark:text-primary-400"
                                    x-html="icon(result.icon ?? group.key)"></span>
                                <span class="min-w-0">
                                    <span class="block truncate text-sm font-medium text-gray-950 dark:text-white" x-text="result.title"></span>
                                    <span class="block truncate text-xs text-gray-500 dark:text-gray-400" x-show="result.subtitle"
                                        x-text="result.subtitle"></span>
                                </span>
                            </a>
                        </template>
                    </div>
                </section>
            </template>

            {{-- Enter before the answer has arrived: placeholders for what the server is still finding, below what the browser already has. --}}
            <div x-show="waiting" class="animate-pulse space-y-5" aria-hidden="true">
                @foreach ([3, 2] as $cards)
                    <div>
                        <div class="mb-3 h-4 w-32 rounded bg-gray-200 dark:bg-white/10"></div>
                        <div class="space-y-2">
                            @for ($card = 0; $card < $cards; $card++)
                                <div class="flex items-center gap-3 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                                    <div class="h-10 w-10 shrink-0 rounded-md bg-gray-200 dark:bg-white/10"></div>
                                    <div class="min-w-0 flex-1 space-y-2">
                                        <div class="h-3 w-2/5 rounded bg-gray-200 dark:bg-white/10"></div>
                                        <div class="h-3 w-3/5 rounded bg-gray-200 dark:bg-white/10"></div>
                                    </div>
                                </div>
                            @endfor
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
</div>
