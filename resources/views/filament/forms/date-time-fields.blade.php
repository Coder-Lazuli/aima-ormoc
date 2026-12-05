{{--
    A past moment as a typed date and a typed time, with the time held to what the chosen date
    allows. All in the browser; the value reaches the server with the form.

    Variables:
      $earliest      the first moment allowed ("Y-m-d H:i"), or null
      $latestIsNow   the last moment allowed is now (the browser's clock)
      $fieldLabel, $isRequired, $helper   the field's label, whether it is required, its help text
--}}
@php
    $statePath = $getStatePath();
@endphp

<div
    x-data="{
        state: $wire.$entangle(@js($statePath)),
        earliest: @js($earliest),
        latestIsNow: @js($latestIsNow),
        date: '',
        time: '',
        init() {
            this.split(this.state);
            this.$watch('state', (value) => this.split(value));
        },
        split(value) {
            const found = String(value ?? '').match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/);

            this.date = found ? found[1] : '';
            this.time = found ? found[2] : '';
        },
        pad(number) { return String(number).padStart(2, '0'); },
        stamp(moment) {
            return moment.getFullYear() + '-' + this.pad(moment.getMonth() + 1) + '-' + this.pad(moment.getDate())
                + ' ' + this.pad(moment.getHours()) + ':' + this.pad(moment.getMinutes());
        },
        latest() { return this.latestIsNow ? this.stamp(new Date()) : null; },
        minDate() { return this.earliest ? this.earliest.slice(0, 10) : null; },
        maxDate() { return this.latest() ? this.latest().slice(0, 10) : null; },
        minTime() { return this.earliest && this.date === this.minDate() ? this.earliest.slice(11) : null; },
        maxTime() { return this.latest() && this.date === this.maxDate() ? this.latest().slice(11) : null; },
        clock(time) {
            const [hours, minutes] = time.split(':').map(Number);

            return ((hours % 12) || 12) + ':' + this.pad(minutes) + (hours < 12 ? ' AM' : ' PM');
        },
        get limit() {
            if (this.minTime()) { return 'Earliest on this date: ' + this.clock(this.minTime()); }

            return '';
        },
        commit() {
            if (this.date === '') {
                this.state = null;

                return;
            }

            // Only a date so far: start the time at the earliest the date allows.
            let value = this.date + ' ' + (this.time !== '' ? this.time : (this.minTime() ?? '00:00'));

            if (this.earliest && value < this.earliest) { value = this.earliest; }
            if (this.latest() && value > this.latest()) { value = this.latest(); }

            this.split(value);
            this.state = value;
        },
    }"
    class="fi-fo-field"
>
    <div class="fi-fo-field-label-ctn">
        <label class="fi-fo-field-label">
            <span class="fi-fo-field-label-content">{{ $fieldLabel }}@if ($isRequired)<sup class="fi-fo-field-label-required-mark">*</sup>@endif</span>
        </label>
    </div>

    <div class="flex flex-wrap gap-3">
        <div class="min-w-0 basis-44">
            <x-filament::input.wrapper>
                <x-filament::input
                    type="date"
                    aria-label="Date"
                    x-model="date"
                    x-bind:min="minDate()"
                    x-bind:max="maxDate()"
                    x-on:change="commit()"
                />
            </x-filament::input.wrapper>
        </div>

        <div class="min-w-0 basis-36">
            <x-filament::input.wrapper>
                <x-filament::input
                    type="time"
                    step="60"
                    aria-label="Time"
                    x-model="time"
                    x-bind:min="minTime()"
                    x-bind:max="maxTime()"
                    x-on:change="commit()"
                />
            </x-filament::input.wrapper>
        </div>
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400" x-show="limit !== ''" x-text="limit"></p>

    @if (filled($helper))
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ $helper }}</p>
    @endif

    @error($statePath)
        <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
    @enderror
</div>