<x-filament-panels::page>
    {{--
        R5.4. Nothing on this page talks to the server until Save, and the server
        does no grouping: it hands over the facility's combinations once.

        Rows are built in the browser from each combination's effective value
        (staged, else stored) and merge only combinations that share both
        threshold and public-alerts state. They are rebuilt when the dropdown
        changes and after Save, not on every click, so a row does not move under
        the cursor while it is being adjusted. Save sends only the combinations
        that changed.
    --}}
    @php
        $canConfigure = $this->canConfigure();
        $showsAlerts = $this->showsAlerts();
        $setupPending = $this->setupPending();
    @endphp

    <div
        x-data="{
            combos: @js($this->combinations()),
            groupBy: 'type',
            staged: {},
            rows: [],
            saving: false,

            init() {
                this.regroup();
                this.$watch('groupBy', () => this.regroup());
            },

            effective(combo) { return this.staged[combo.id] ?? combo.threshold; },

            regroup() {
                const buckets = new Map();

                [...this.combos].sort((a, b) => a.order - b.order).forEach((combo) => {
                    const group = this.groupBy === 'type' ? combo.typeLabel
                        : this.groupBy === 'component' ? combo.componentKey
                        : String(combo.id);
                    const key = [group, this.effective(combo), combo.alerts ? 1 : 0].join('#');

                    if (! buckets.has(key)) {
                        buckets.set(key, []);
                    }

                    buckets.get(key).push(combo);
                });

                this.rows = [...buckets.entries()].map(([key, members]) => {
                    const first = members[0];

                    return {
                        key,
                        ids: members.map((m) => m.id),
                        value: this.effective(first),
                        alerts: first.alerts,
                        available: first.available,
                        group: this.groupBy === 'type' ? first.typeLabel
                            : this.groupBy === 'component' ? first.componentLabel
                            : first.typeLabel + ' · ' + first.componentLabel,
                        covers: this.groupBy === 'type'
                            ? (members.length === 4 ? 'All components' : members.map((m) => m.componentLabel).join(', '))
                            : this.groupBy === 'component'
                                ? (members.length === 8 ? 'All blood types' : members.map((m) => m.typeLabel).join(', '))
                                : '',
                    };
                });
            },

            step(row, delta) {
                const next = Math.max(0, row.value + delta);
                row.value = next;

                row.ids.forEach((id) => {
                    const stored = this.combos.find((c) => c.id === id).threshold;

                    if (next === stored) {
                        delete this.staged[id];
                    } else {
                        this.staged[id] = next;
                    }
                });
            },

            changed(row) { return row.ids.some((id) => id in this.staged); },

            dirty() { return Object.keys(this.staged).length > 0; },

            async save() {
                this.saving = true;

                try {
                    const refreshed = await $wire.save(this.staged);

                    if (refreshed) {
                        this.combos = refreshed;
                        this.staged = {};
                        this.regroup();
                    }
                } finally {
                    this.saving = false;
                }
            },

            async finish() {
                this.saving = true;

                try {
                    const refreshed = await $wire.finishSetup(this.staged);

                    if (refreshed) {
                        this.combos = refreshed;
                        this.staged = {};
                        this.regroup();
                    }
                } finally {
                    this.saving = false;
                }
            },
        }"
        class="flex min-w-0 flex-col gap-6"
    >
        @if ($setupPending)
            <x-filament::section>
                <x-slot name="heading">Finish setting up this facility</x-slot>

                <p class="text-sm leading-6 text-gray-600 dark:text-gray-400">
                    Review the scarcity thresholds below and the public settings (the
                    <strong>Public settings</strong> button above), then finish. The defaults are
                    fine to keep. You will not be asked again.
                </p>
            </x-filament::section>
        @endif

        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-3">
            <label for="scarcity-group-by" class="text-sm font-medium whitespace-nowrap text-gray-950 dark:text-white">Group by</label>

            <x-filament::input.wrapper class="w-full sm:w-56">
                <x-filament::input.select id="scarcity-group-by" x-model="groupBy">
                    <option value="type">Blood type</option>
                    <option value="component">Component</option>
                    <option value="none">None</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>

        <x-filament::section :compact="true">
            <template x-if="rows.length === 0">
                <p class="text-sm text-gray-600 dark:text-gray-400">No scarcity thresholds. They are provisioned automatically when a facility is verified.</p>
            </template>

            <div
                class="overflow-x-auto rounded-lg focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 dark:focus-visible:outline-primary-400"
                role="region"
                aria-label="Scarcity thresholds"
                tabindex="0"
                x-show="rows.length > 0"
                x-cloak
            >
                <table class="w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                    <caption class="sr-only">Scarcity thresholds by blood type and component, in units</caption>
                    <thead class="bg-gray-50 text-gray-950 dark:bg-white/5 dark:text-white">
                        <tr>
                            <th scope="col" class="px-4 py-3 text-start font-medium">Combination</th>
                            <th scope="col" class="px-4 py-3 text-start font-medium" x-show="groupBy !== 'none'">Covers</th>
                            <th scope="col" class="px-4 py-3 text-start font-medium whitespace-nowrap">Threshold (units)</th>
                            @if ($showsAlerts)
                                <th scope="col" class="px-4 py-3 text-start font-medium whitespace-nowrap">Public alerts</th>
                            @endif
                            <th scope="col" class="px-4 py-3 text-start font-medium" x-show="groupBy === 'none'">Available</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 text-gray-600 dark:divide-white/10 dark:text-gray-400">
                        <template x-for="row in rows" :key="groupBy + '|' + row.key">
                            <tr>
                                <th scope="row" class="px-4 py-3 text-start font-medium text-gray-950 dark:text-white" x-text="row.group"></th>
                                <td class="min-w-48 px-4 py-3" x-show="groupBy !== 'none'" x-text="row.covers"></td>
                                <td class="px-4 py-3">
                                    <div class="flex items-center gap-2">
                                        @if ($canConfigure)
                                            <x-filament::icon-button
                                                :icon="\Filament\Support\Icons\Heroicon::Minus"
                                                color="gray"
                                                size="sm"
                                                label="Decrease threshold"
                                                x-on:click="step(row, -1)"
                                                x-bind:disabled="row.value === 0 || saving"
                                            />
                                        @endif

                                        <span
                                            class="min-w-10 text-center text-gray-950 tabular-nums dark:text-white"
                                            x-bind:class="{ 'font-bold': changed(row), 'font-normal': ! changed(row) }"
                                            x-text="row.value"
                                        ></span>

                                        @if ($canConfigure)
                                            <x-filament::icon-button
                                                :icon="\Filament\Support\Icons\Heroicon::Plus"
                                                color="gray"
                                                size="sm"
                                                label="Increase threshold"
                                                x-on:click="step(row, 1)"
                                                x-bind:disabled="saving"
                                            />
                                        @endif
                                    </div>
                                </td>
                                @if ($showsAlerts)
                                    <td class="px-4 py-3" x-text="row.alerts ? 'On' : 'Off'"></td>
                                @endif
                                <td class="px-4 py-3 whitespace-nowrap tabular-nums" x-show="groupBy === 'none'" x-text="row.available + ' units'"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        @if ($canConfigure)
            <div class="flex flex-wrap items-center gap-3" x-bind:aria-busy="saving">
                <x-filament::button x-on:click="save()" x-bind:disabled="! dirty() || saving">
                    Save changes
                </x-filament::button>

                @if ($setupPending)
                    <x-filament::button color="success" x-on:click="finish()" x-bind:disabled="saving">
                        Save and finish setup
                    </x-filament::button>
                @endif

                <span class="text-sm text-gray-600 dark:text-gray-400" role="status" x-show="dirty()" x-cloak>Unsaved changes.</span>
            </div>
        @endif
    </div>
</x-filament-panels::page>
