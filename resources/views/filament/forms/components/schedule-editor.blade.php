<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    {{-- A client-side editor: add, remove, change a day, switch a row to 24 hours and
         the row counter all happen in the browser with no server request. The rows
         are pushed into the form state (deferred, no request) and the server
         validates the whole list when the form is submitted. wire:ignore keeps
         Livewire from morphing the rows while they are being edited. --}}
    <div
        wire:ignore
        class="bsf-schedule-editor flex flex-col gap-2"
        x-data="{
            path: @js($getStatePath()),
            days: @js(\App\Filament\Forms\Components\ScheduleEditor::DAYS),
            max: @js(count(\App\Filament\Forms\Components\ScheduleEditor::DAYS)),
            new24h: @js($field->newRowsAre24Hours()),
            defaultOpen: @js(\App\Filament\Forms\Components\ScheduleEditor::DEFAULT_OPEN),
            defaultClose: @js(\App\Filament\Forms\Components\ScheduleEditor::DEFAULT_CLOSE),
            rows: [],
            init() {
                const stored = $wire.$get(this.path) ?? [];
                this.rows = this.inWeekOrder(JSON.parse(JSON.stringify(Array.isArray(stored) ? stored : Object.values(stored))));
                this.$watch('rows', () => {
                    // Always keep the rows in week order (Sunday first): a day added back, or
                    // a row's day changed, lands in its place, not at the end.
                    const ordered = this.inWeekOrder(this.rows);

                    if (ordered.some((row, i) => row !== this.rows[i])) {
                        this.rows = ordered;

                        return;
                    }

                    this.push();
                });
            },
            inWeekOrder(rows) {
                const place = (row) => { const i = this.days.indexOf(row.day); return i === -1 ? this.days.length : i; };

                return [...rows].sort((a, b) => place(a) - place(b));
            },
            push() {
                $wire.$set(this.path, JSON.parse(JSON.stringify(this.rows)), false);
            },
            options(row) {
                return this.days.filter((day) => day === row.day || ! this.rows.some((other) => other !== row && other.day === day));
            },
            add() {
                const day = this.days.find((candidate) => ! this.rows.some((row) => row.day === candidate));

                if (day === undefined || this.rows.length >= this.max) {
                    return;
                }

                this.rows.push({ day, is_24h: this.new24h, open: this.defaultOpen, close: this.defaultClose });
            },
            remove(index) {
                this.rows.splice(index, 1);
            },
        }"
    >
        <div class="flex items-center justify-between gap-2">
            <strong class="text-sm">
                {{ $getLabel() }} (<span x-text="rows.length"></span>/<span x-text="max"></span>)
            </strong>

            <x-filament::button
                type="button"
                size="sm"
                color="gray"
                icon="heroicon-m-plus"
                x-on:click="add()"
                x-bind:disabled="rows.length >= max"
            >
                Add day
            </x-filament::button>
        </div>

        <div x-show="rows.length > 0" class="overflow-x-auto p-0.5">
            <div
                class="grid min-w-[32rem] grid-cols-[minmax(8rem,1.2fr)_4rem_minmax(7rem,1fr)_minmax(7rem,1fr)_2.5rem] items-center gap-x-3 gap-y-2"
            >
                <span class="text-[0.8125rem] font-medium">Day</span>
                <span class="text-center text-[0.8125rem] font-medium">24h</span>
                <span class="text-[0.8125rem] font-medium">Opens</span>
                <span class="text-[0.8125rem] font-medium">Closes</span>
                <span></span>

                <template x-for="(row, index) in rows" :key="index">
                    <div class="contents">
                        <x-filament::input.wrapper>
                            <x-filament::input.select x-model="row.day">
                                <template x-for="day in options(row)" :key="day">
                                    <option :value="day" x-text="day" :selected="day === row.day"></option>
                                </template>
                            </x-filament::input.select>
                        </x-filament::input.wrapper>

                        <div class="flex justify-center">
                            <button
                                type="button"
                                role="switch"
                                class="fi-fo-toggle fi-toggle"
                                x-bind:aria-checked="row.is_24h ? 'true' : 'false'"
                                x-bind:class="row.is_24h ? 'fi-toggle-on fi-color fi-color-primary fi-bg-color-600 fi-text-color-600 dark:fi-bg-color-600' : 'fi-toggle-off'"
                                x-on:click="row.is_24h = ! row.is_24h"
                            >
                                <div>
                                    <div aria-hidden="true"></div>
                                    <div aria-hidden="true"></div>
                                </div>
                            </button>
                        </div>

                        <template x-if="! row.is_24h">
                            <x-filament::input.wrapper>
                                <x-filament::input type="time" x-model="row.open" />
                            </x-filament::input.wrapper>
                        </template>
                        <template x-if="! row.is_24h">
                            <x-filament::input.wrapper>
                                <x-filament::input type="time" x-model="row.close" />
                            </x-filament::input.wrapper>
                        </template>
                        <span x-show="row.is_24h" class="col-span-2 text-sm opacity-75">Open 24 hours</span>

                        <div class="flex justify-center">
                            <x-filament::icon-button
                                type="button"
                                icon="heroicon-m-trash"
                                color="danger"
                                size="sm"
                                label="Remove this day"
                                x-on:click="remove(index)"
                            />
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <p x-show="rows.length === 0" class="text-sm opacity-75">No days added yet.</p>
    </div>
</x-dynamic-component>
