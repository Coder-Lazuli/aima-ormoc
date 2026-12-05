{{--
    Picking the blood drive an attempt came from: cards, ongoing pinned above finished. It
    opens on the drives running now (filled up to five with the latest finished ones), and the
    search box reaches every other drive: typing asks the server, debounced, for matches. The
    choice itself is held in the field's state and reaches the server with Next or Submit.

    Variables:
      $drives  the opening list: id, venue, host, hours, ongoing, start, end
      $total   how many it holds
--}}
@php
    $statePath = $getStatePath();
@endphp
<div
    x-data="{
        state: $wire.$entangle(@js($statePath)),
        drives: @js($drives),
        total: @js($total),
        query: '',
        error: '',
        searching: false,
        chosen: null,
        timer: null,
        sequence: 0,
        init() {
            this.chosen = this.drives.find((drive) => String(drive.id) === String(this.state)) ?? null;
        },
        search() {
            clearTimeout(this.timer);
            const mine = ++this.sequence;
            this.searching = true;
            this.error = '';

            this.timer = setTimeout(async () => {
                try {
                    const result = await $wire.searchDrives(this.query.trim());

                    // An older answer must not replace a newer one.
                    if (mine === this.sequence) {
                        this.drives = result.drives;
                        this.total = result.total;
                    }
                } catch {
                    if (mine === this.sequence) this.error = 'Search failed. Change the search to try again.';
                } finally {
                    if (mine === this.sequence) this.searching = false;
                }
            }, 300);
        },
        choose(drive) {
            this.state = drive.id;
            this.chosen = drive;
            $dispatch('drive-chosen', { id: drive.id, start: drive.start, end: drive.end, label: drive.hours });
        },
        get ongoing() {
            return this.drives.filter((drive) => drive.ongoing);
        },
        get finished() {
            return this.drives.filter((drive) => !drive.ongoing);
        },
    }"
    class="fi-fo-field grid gap-4"
>
    <p role="status" class="text-sm text-gray-600 dark:text-gray-400" x-show="searching" x-cloak>Searching...</p>
    <p role="alert" class="text-sm text-danger-600 dark:text-danger-400" x-show="error" x-text="error" x-cloak></p>
    <template x-if="drives.length === 0 && query.trim() === ''">
        <p class="text-sm text-gray-600 dark:text-gray-400">There is no blood drive to link to. A drive can be linked once it has started, and only if this facility hosts it or accepted its invitation. Go back and choose "This blood bank".</p>
    </template>

    <div class="grid gap-4" x-show="drives.length > 0 || query.trim() !== ''" x-cloak>
        <div class="grid gap-3">
            <x-filament::input.wrapper>
                <x-filament::input type="search" aria-label="Search drives by venue, host or date" x-model="query" x-on:input="search()" placeholder="Search any drive by venue, host or date" autocomplete="off" x-on:keydown.enter.prevent />
            </x-filament::input.wrapper>
        </div>

        <p class="text-sm text-gray-600 dark:text-gray-400" x-show="chosen" x-cloak>
            Chosen: <strong x-text="chosen?.venue"></strong>, <span x-text="chosen?.hours"></span>
        </p>

        <section x-show="ongoing.length > 0">
            <h4 class="mb-2 text-sm font-semibold text-gray-600 dark:text-gray-400">Happening now</h4>
            <div class="grid gap-2">
                <template x-for="drive in ongoing" :key="drive.id">
                    <button type="button" class="grid w-full gap-1 rounded-lg border border-gray-300 bg-white px-4 py-3 text-start enabled:hover:bg-gray-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 disabled:cursor-not-allowed disabled:opacity-60 aria-pressed:border-primary-600 aria-pressed:ring-1 aria-pressed:ring-primary-600 dark:border-white/10 dark:bg-white/5 dark:enabled:hover:bg-white/10 dark:focus-visible:outline-primary-500 dark:aria-pressed:border-primary-500 dark:aria-pressed:ring-primary-500" x-on:click="choose(drive)" :aria-pressed="String(state) === String(drive.id)">
                        <div class="flex flex-wrap items-center gap-2 text-sm font-semibold"><span x-text="drive.venue"></span><x-filament::badge color="success">Ongoing</x-filament::badge></div>
                        <div class="text-sm text-gray-600 dark:text-gray-400" x-text="'Hosted by ' + drive.host"></div>
                        <div class="text-sm text-gray-600 dark:text-gray-400" x-text="drive.hours"></div>
                    </button>
                </template>
            </div>
        </section>

        <section x-show="finished.length > 0">
            <h4 class="mb-2 text-sm font-semibold text-gray-600 dark:text-gray-400" x-text="query.trim() === '' ? 'Latest finished' : 'Finished'"></h4>
            <div class="grid gap-2">
                <template x-for="drive in finished" :key="drive.id">
                    <button type="button" class="grid w-full gap-1 rounded-lg border border-gray-300 bg-white px-4 py-3 text-start enabled:hover:bg-gray-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 disabled:cursor-not-allowed disabled:opacity-60 aria-pressed:border-primary-600 aria-pressed:ring-1 aria-pressed:ring-primary-600 dark:border-white/10 dark:bg-white/5 dark:enabled:hover:bg-white/10 dark:focus-visible:outline-primary-500 dark:aria-pressed:border-primary-500 dark:aria-pressed:ring-primary-500" x-on:click="choose(drive)" :aria-pressed="String(state) === String(drive.id)">
                        <div class="flex flex-wrap items-center gap-2 text-sm font-semibold"><span x-text="drive.venue"></span><x-filament::badge color="gray">Finished</x-filament::badge></div>
                        <div class="text-sm text-gray-600 dark:text-gray-400" x-text="'Hosted by ' + drive.host"></div>
                        <div class="text-sm text-gray-600 dark:text-gray-400" x-text="drive.hours"></div>
                    </button>
                </template>
            </div>
        </section>

        <p class="text-sm text-gray-600 dark:text-gray-400" x-show="query.trim() !== '' && drives.length === 0 && ! searching && !error" x-cloak>
            No drive matches. Try the venue, the host's name or a date such as "Oct 14".
        </p>

        <p class="text-sm text-gray-600 dark:text-gray-400" x-show="query.trim() !== '' && total > drives.length" x-cloak
           x-text="'Showing ' + drives.length + ' of ' + total + ' matches. Narrow the search to see others.'"></p>

        <p class="text-sm text-gray-600 dark:text-gray-400" x-show="query.trim() === ''" x-cloak>
            Older drives: search by venue, host or date.
        </p>
    </div>
    @error($statePath)
        <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
    @enderror
</div>
