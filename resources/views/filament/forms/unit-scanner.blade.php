{{--
    Choosing units for a batch: staff scan (or type) a unit's number, or click a unit in the list under the added ones. Nothing is
    saved here: the added units are held in the field's state and reach the server with Submit, which checks every unit again.

    A unit is named by one number: its serial number (the system's own or one it arrived with), or a DIN. A DIN is shared by the
    components of one donation, so once the number is a DIN the box asks for the product code in a second box. The number is
    looked for among the units already on the page first, so a scan of a listed unit asks the server for nothing; anything else is
    checked by the server (checkScan), which also says when the number is a DIN, and covers the units a list has not loaded and
    those still in screening.

    Clicking a listed unit adds it, the X of an added unit puts it back, and once a blood request has all its slots
    filled, or nothing in the list can be added any more, the list is gone. A list is optional: a page that gives none (receiving a
    batch) has only the added units.

    Variables:
      $note        a line above the box (text, or HTML made by the page), or none
      $initial     the cards already added when the page opens (a unit the page was opened for), or none
      $compatible  the first cards of the list, or null for no list
      $total       how many units the list has (without the added ones)
      $label       the list's heading: "Compatible" or "Stored"
      $slots       for a blood request, how many units each component still takes (by its label), or null
      $signature   what the list is for; a new one starts the step again
      $saved       on Manage units, the cards of the units the thing has now: Reset goes back to them
      $scanLabel   the scan button's words, "Add unit" unless the page says (Move units: "Move unit")
      $resetInline true when Reset sits beside the heading of the chosen units, for a page whose footer cannot hold it
      $search      false when the list has no search box (Move units: a unit is found by scanning it)
      $scan        false when nothing is added by scanning (Turn units down): the scan box is gone
      $emptyText   what is said while no unit is chosen
      $alwaysList  true when the list stays while every unit in it is blocked (Issue units: the linked units that cannot leave, each saying why)
      $listEmptyText  what is said while the list has no unit, when it is not the default
      $title       the heading of the chosen units, when it is not "In the batch" or "Added" ("Moved")
      $announcesCount  true when the page's Next button waits for a unit to be chosen (Issue units): the box tells it how many are
                   (a `unit-scanner-count` event, which `unit-scanner-ask` asks for again)
      $single      true when only one unit can be chosen (Record crossmatch): choosing another puts the first back in the list
      $managing    true on Manage units (the page's Reset button, in the wizard's footer, talks to this by events)
      A card may carry `locked` (with `lockedReason`): a unit that is in the set but cannot be taken out, as another
      facility's unit on a request is; it has no X and does not count against the slots. `handling` and `batch` say who holds
      it and in which batch.
      A card may carry `other`: another facility's unit on a request. Taking it out declines it, so it moves to the "Declined from
        other facilities" section, shown only while it holds a unit, where a click puts it back; it is never offered in the list.
      A card may carry `blocked`, the reason it cannot be added: it is faded and says why. A card with a `url` has its serial
        number as a link to the unit.
--}}
@php
    $statePath = $getStatePath();
@endphp
<div wire:key="unit-scanner-{{ md5($signature ?? '') }}" x-data="{
    state: $wire.$entangle(@js($statePath)),
    items: @js($initial ?? []),
    declined: [],
    compatible: @js($compatible ?? []),
    total: @js($total ?? 0),
    slots: @js($slots ?? null),
    saved: @js($saved ?? []),
    managing: @js($managing ?? false),
    announcesCount: @js($announcesCount ?? false),
    single: @js($single ?? false),
    title: @js($title ?? null),
    hasList: @js(isset($compatible)),
    serial: '',
    product: '',
    needsProduct: false,
    query: '',
    message: '',
    error: '',
    busy: false,
    searching: false,
    loading: false,
    timer: null,
    sequence: 0,
    init() {
        // The server may empty the list (another target was chosen): the units go back to the list.
        this.$watch('state', (value) => {
            const kept = Array.isArray(value) ? value : [];

            for (const item of this.items.filter((item) => !kept.includes(item.serial))) {
                this.putBack(item);
            }

            this.items = this.items.filter((item) => kept.includes(item.serial));
        });

        // Reset and Next sit in the wizard's footer, outside this component: they are told when the units differ from the saved ones.
        if (this.managing || this.announcesCount) {
            this.$watch('items', () => this.announce());
            this.announce();
        }
    },
    // Tells the footer's Reset and Next whether the units differ from the saved ones; they ask again when they are drawn again.
    announce() {
        if (this.managing) this.$dispatch('unit-scanner-changed', this.changed());
        if (this.announcesCount) this.$dispatch('unit-scanner-count', this.items.length);
    },
    // For a blood request: what it still needs, by component, from the slots it takes and the units added so far. Locked units
    // are not counted: they hold slots of their own.
    needs() {
        if (!this.slots) return [];

        return Object.keys(this.slots)
            .map((component) => ({ component, count: this.slots[component] - this.items.filter((item) => item.component === component && !item.locked).length }))
            .filter((need) => need.count > 0);
    },
    // For a blood request: every open slot has its unit, so there is nothing left to choose from.
    slotsFull() {
        if (!this.slots) return false;

        const components = Object.keys(this.slots);

        return components.length > 0
            && components.every((component) => this.items.filter((item) => item.component === component && !item.locked).length >= this.slots[component]);
    },
    // Nothing left to choose: units are added, every listed one is blocked (its component's slots are taken, or it failed
    // crossmatching) and there is no more to load. Not while a search is typed, or its box would go with the list.
    exhausted() {
        return this.items.length > 0
            && this.query.trim() === ''
            && this.compatible.length >= this.total
            && this.compatible.every((card) => this.blockedFor(card));
    },
    // Whether the list under the added units is on the page: not once a blood request has everything, nothing is left to add, or, when
    // only one unit can be chosen, that unit is chosen (it comes back when the unit is taken out).
    listShown() {
        if (this.single && this.items.length > 0) return false;

        return !this.slotsFull() && !this.exhausted();
    },
    serials() {
        return this.items.map((item) => item.serial);
    },
    // Why a listed unit cannot be added now: its own reason, or its component's open slots are all taken.
    blockedFor(card) {
        if (card.blocked) return card.blocked;

        if (this.slots) {
            const taken = this.items.filter((item) => item.component === card.component && !item.locked).length;

            if ((this.slots[card.component] ?? 0) - taken <= 0) return 'No open slot left for this component.';
        }

        return null;
    },
    // One unit only: choosing another puts the one chosen back in the list.
    makeRoom() {
        if (!this.single) return;

        for (const item of this.items.splice(0)) {
            this.putBack(item);
        }
    },
    add(card) {
        const reason = this.blockedFor(card);

        if (reason) {
            this.message = reason;
            return false;
        }

        this.makeRoom();
        this.compatible = this.compatible.filter((other) => other.serial !== card.serial);
        this.items.push(card);
        this.state = this.serials();
        this.total = Math.max(0, this.total - 1);
        this.message = '';

        return true;
    },
    // A unit that leaves the added ones goes back to the list it came from, unless it was not one the list offers.
    putBack(item) {
        if (item.other) {
            if (!this.declined.some((other) => other.serial === item.serial)) this.declined.push(item);

            return;
        }

        if (!this.hasList || item.waiting || item.other || this.compatible.some((other) => other.serial === item.serial)) return;

        this.compatible.push({ ...item, blocked: null });
        this.total += 1;
    },
    release(index) {
        if (this.items[index].locked) {
            this.message = this.items[index].lockedReason || 'This unit cannot be taken out.';
            return;
        }

        const [item] = this.items.splice(index, 1);

        this.putBack(item);
        this.state = this.serials();
        this.message = '';
    },
    // A declined unit is put back on the request.
    restore(index) {
        const [item] = this.declined.splice(index, 1);

        this.items.push(item);
        this.state = this.serials();
        this.message = '';
    },
    // Whether the added units differ from the saved ones.
    changed() {
        const now = this.serials().slice().sort().join('|');

        return now !== this.saved.map((card) => card.serial).sort().join('|');
    },
    // Back to the saved units: what was added goes back to the list, what was taken out leaves it again.
    reset() {
        const keep = this.saved.map((card) => card.serial);

        for (const item of this.items.filter((item) => !keep.includes(item.serial))) {
            this.putBack(item);
        }

        const listed = this.compatible.filter((card) => keep.includes(card.serial)).length;

        this.compatible = this.compatible.filter((card) => !keep.includes(card.serial));
        this.total = Math.max(0, this.total - listed);
        this.items = this.saved.map((card) => ({ ...card }));
        this.declined = [];
        this.state = this.serials();
        this.message = '';
    },
    same(a, b) {
        return a.trim().toLowerCase() === b.trim().toLowerCase();
    },
    async scan() {
        if (this.busy) return;

        if (this.serial.trim() === '') {
            this.message = 'Enter or scan the number.';
            return;
        }

        if (this.needsProduct && this.product.trim() === '') {
            this.message = 'Enter the product code.';
            return;
        }

        // A DIN with its product code, or else a serial number (the system's own or one the unit arrived with).
        const matches = (unit) => this.needsProduct
            ? (unit.din !== '' && unit.din !== undefined && this.same(unit.din, this.serial) && this.same(unit.product ?? '', this.product))
            : (this.same(unit.serial, this.serial) || (unit.external !== '' && unit.external !== undefined && this.same(unit.external, this.serial)));

        // Already added, or on the page already: no need to ask the server.
        if (this.items.some(matches)) {
            this.message = 'Already scanned.';
            return;
        }

        const listed = this.compatible.find(matches);

        if (listed) {
            if (this.add(listed)) this.clearBoxes();

            return;
        }

        // A number that is the DIN of a unit on the page names several units until the product code is given.
        if (!this.needsProduct && this.items.concat(this.compatible).some((unit) => unit.din !== '' && unit.din !== undefined && this.same(unit.din, this.serial))) {
            this.askProduct();
            return;
        }

        this.busy = true;
        this.message = '';

        try {
            const result = await $wire.checkScan(
                this.needsProduct ? 'label' : 'serial',
                this.needsProduct ? null : this.serial.trim(),
                this.needsProduct ? this.serial.trim() : null,
                this.needsProduct ? this.product.trim() : null,
                this.serials(),
            );

            if (result.needsProduct) {
                this.askProduct();
            } else if (result.ok) {
                this.makeRoom();
                this.compatible = this.compatible.filter((other) => other.serial !== result.unit.serial);
                this.items.push(result.unit);
                this.state = this.serials();
                this.clearBoxes();
            } else {
                this.message = result.reason;
            }
        } catch {
            this.message = 'The unit could not be checked. Try again.';
        } finally {
            this.busy = false;
        }
    },
    // The number is a DIN: its product code is asked for in the second box.
    askProduct() {
        this.needsProduct = true;
        this.message = '';
        this.$nextTick(() => this.$refs.product?.focus());
    },
    clearBoxes() {
        this.serial = '';
        this.product = '';
        this.needsProduct = false;
        this.$nextTick(() => this.$refs.first?.focus());
    },
    search() {
        clearTimeout(this.timer);
        const mine = ++this.sequence;
        this.searching = true;
        this.error = '';

        this.timer = setTimeout(async () => {
            try {
                const result = await $wire.openUnits(0, this.query.trim(), this.serials());

                // An older answer must not replace a newer one.
                if (mine === this.sequence) {
                    this.compatible = result.cards;
                    this.total = result.total;
                }
            } catch {
                if (mine === this.sequence) this.error = 'Search failed. Change the search to try again.';
            } finally {
                if (mine === this.sequence) this.searching = false;
            }
        }, 300);
    },
    async more() {
        this.loading = true;
        this.error = '';

        try {
            const result = await $wire.openUnits(this.compatible.length, this.query.trim(), this.serials());
            const have = this.compatible.map((card) => card.serial);

            this.compatible.push(...result.cards.filter((card) => !have.includes(card.serial)));
            this.total = result.total;
        } catch {
            this.error = 'Could not load more. Use View more to try again.';
        } finally {
            this.loading = false;
        }
    },
}" x-on:unit-scanner-reset.window="reset()" x-on:unit-scanner-ask.window="announce()" class="fi-fo-field grid gap-4">
    @if ($note ?? null)
        <p class="text-sm text-gray-950 dark:text-white">{{ $note }}</p>
    @endif

    {{-- A blood request's banner follows the units added: red while something is still to be filled, green once nothing is. --}}
    <div x-show="slots" x-cloak>
        <div role="status" class="flex items-center gap-3 rounded-lg bg-danger-50 px-4 py-3 text-sm font-medium text-danger-700 ring-1 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-400 dark:ring-danger-400/30"
            x-show="needs().length > 0">
            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-6 w-6 shrink-0" />
            <p>Missing:
                <template x-for="(need, index) in needs()" :key="need.component"><span><strong class="font-bold" x-text="need.count + ' ' + need.component.toLowerCase()"></strong><span x-text="index < needs().length - 1 ? ', ' : '.'"></span></span></template>
            </p>
        </div>

        <div role="status" class="flex items-center gap-3 rounded-lg bg-success-50 px-4 py-3 text-sm font-medium text-success-700 ring-1 ring-success-600/20 dark:bg-success-400/10 dark:text-success-400 dark:ring-success-400/30"
            x-show="needs().length === 0">
            <x-filament::icon icon="heroicon-m-check-circle" class="h-6 w-6 shrink-0" />
            <p>Every open slot of the request has its unit.</p>
        </div>
    </div>

    @if ($scan ?? true)
    <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto]">
        <div class="grid gap-2" x-bind:class="needsProduct ? 'sm:grid-cols-2' : ''">
            <x-filament::input.wrapper>
                <x-filament::input type="text" x-model="serial" x-ref="first" aria-label="Serial number or DIN" placeholder="Scan or type the serial number or DIN"
                    maxlength="64" autocomplete="off" x-on:input="needsProduct = false; product = ''" x-on:keydown.enter.prevent="scan()" />
            </x-filament::input.wrapper>
            {{-- Only once the number is a DIN: a DIN alone does not name one unit. --}}
            <x-filament::input.wrapper x-show="needsProduct" x-cloak>
                <x-filament::input type="text" x-model="product" x-ref="product" aria-label="Product code" placeholder="Product code" maxlength="32"
                    autocomplete="off" x-on:keydown.enter.prevent="scan()" />
            </x-filament::input.wrapper>
        </div>

        <x-filament::button type="button" color="gray" x-on:click="scan()" x-bind:disabled="busy">{{ $scanLabel ?? 'Add unit' }}</x-filament::button>
    </div>
    @endif

    <p role="alert" class="text-sm text-danger-600 dark:text-danger-400" x-show="message" x-text="message" x-cloak></p>

    <section class="grid gap-2">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                <span x-text="title || (managing ? 'In the batch' : 'Added')"></span> <span class="font-normal text-gray-600 dark:text-gray-400" x-text="'(' + items.length + ')'"></span>
            </h3>

            @if ($resetInline ?? false)
                <x-filament::button type="button" color="gray" size="xs" x-on:click="reset()" x-bind:disabled="!changed()">Reset</x-filament::button>
            @endif
        </div>

        <p class="text-sm text-gray-600 dark:text-gray-400" x-show="items.length === 0" x-cloak>
            {{ $emptyText ?? 'No unit added yet.' }}
        </p>
        
        <div class="grid grid-cols-2 gap-x-4 gap-y-5 pt-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
            <template x-for="(card, index) in items" :key="card.serial">
                <x-unit-bag :passive="true" remove="release(index)" removeIf="!card.locked" removeLabel="'Take unit ' + card.short + ' out'" faded="false">
                    @include('filament.forms.partials.unit-label')
                    <x-slot:footer>
                        @include('filament.forms.partials.unit-serial')
                    </x-slot:footer>
                </x-unit-bag>
            </template>
        </div>
    </section>

    {{-- Another facility's units taken off the request (Manage units on a request): declined when the changes are saved. --}}
    <section class="grid gap-2" x-show="declined.length > 0" x-cloak>
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
            Declined from other facilities <span class="font-normal text-gray-600 dark:text-gray-400" x-text="'(' + declined.length + ')'"></span>
        </h3>

        <p class="text-sm text-gray-600 dark:text-gray-400">The facility holding each is told why when you save. Click a unit to put it back on the request.</p>

        <div class="grid grid-cols-2 gap-x-4 gap-y-5 pt-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
            <template x-for="(card, index) in declined" :key="card.serial">
                <x-unit-bag x-on:click="restore(index)" faded="false">
                    @include('filament.forms.partials.unit-label')
                    <x-slot:footer>
                        @include('filament.forms.partials.unit-serial')
                    </x-slot:footer>
                </x-unit-bag>
            </template>
        </div>
    </section>

    @if (isset($compatible))
        <section class="grid gap-2" x-show="{{ ($alwaysList ?? false) ? 'true' : 'listShown()' }}">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                {{ $label ?? 'Compatible' }} <span class="font-normal text-gray-600 dark:text-gray-400" x-text="'(' + total + ')'"></span>
            </h3>

            <p role="status" class="text-sm text-gray-600 dark:text-gray-400" x-show="searching" x-cloak>Searching...</p>
            <p role="alert" class="text-sm text-danger-600 dark:text-danger-400" x-show="error" x-text="error" x-cloak></p>

            @if ($search ?? true)
                <x-filament::input.wrapper>
                    <x-filament::input type="search" aria-label="Search by serial number" placeholder="Search by serial number" autocomplete="off"
                        x-model="query" x-on:input="search()" x-on:keydown.enter.prevent />
                </x-filament::input.wrapper>
            @endif

            <p class="text-sm text-gray-600 dark:text-gray-400" x-show="compatible.length === 0 && !searching && !error" x-cloak>
                {{ $listEmptyText ?? 'No unit of this facility to choose from here. A unit still in screening can be scanned.' }}
            </p>

            <div class="grid grid-cols-2 gap-x-4 gap-y-5 pt-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
                <template x-for="card in compatible" :key="card.serial">
                    <x-unit-bag x-on:click="add(card)" ::disabled="!!blockedFor(card)" faded="!!blockedFor(card)">
                        @include('filament.forms.partials.unit-label', ['showBlocked' => true])
                        <x-slot:footer>
                            @include('filament.forms.partials.unit-serial')
                        </x-slot:footer>
                    </x-unit-bag>
                </template>
            </div>

            <div class="flex justify-center" x-show="compatible.length < total" x-cloak>
                <x-filament::button type="button" color="gray" size="sm" x-on:click="more()" x-bind:disabled="loading">
                    View more
                </x-filament::button>
            </div>
        </section>
    @endif
</div>
