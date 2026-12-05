@php
    $statePath = $getStatePath();
    $length = \App\Filament\Forms\CodeInput::LENGTH;
@endphp

<div
    x-data="{
        length: {{ $length }},
        digits: [],
        statePath: @js($statePath),
        completeMethod: @js($completeMethod),
        submitOnPaste: @js($submitOnPaste),
        verifying: false,
        init() {
            this.load($wire.$get(this.statePath));

            // A submit or check ends when its response arrives, whatever the result.
            Livewire.hook('commit', ({ component, respond, fail }) => {
                if (this.verifying && (! $wire.__instance || component.id === $wire.__instance.id)) {
                    respond(() => { this.verifying = false; });
                    fail(() => { this.verifying = false; });
                }
            });
        },
        load(value) {
            const text = String(value ?? '').replace(/\D/g, '').slice(0, this.length);
            this.digits = Array.from({ length: this.length }, (_, i) => text[i] ?? '');
        },
        boxes() { return this.$root.querySelectorAll('input[data-code-digit]'); },
        focusBox(i) { const box = this.boxes()[Math.max(0, Math.min(this.length - 1, i))]; box?.focus(); box?.select(); },
        // Deferred: the value rides along with the next request, it triggers none.
        sync() { $wire.$set(this.statePath, this.digits.join(''), false); },
        complete() { return this.digits.every((digit) => digit !== ''); },
        submit() {
            this.verifying = true;
            this.$nextTick(() => {
                if (this.completeMethod) {
                    $wire[this.completeMethod]();
                } else {
                    this.$root.closest('form')?.requestSubmit();
                }
            });
        },
        type(i, event) {
            const digit = event.target.value.replace(/\D/g, '').slice(-1);
            this.digits[i] = digit;
            event.target.value = digit;
            this.sync();
            if (digit !== '') this.focusBox(i + 1);
            if (digit !== '' && this.complete()) this.submit();
        },
        key(i, event) {
            if (event.key === 'Backspace' && this.digits[i] === '' && i > 0) {
                event.preventDefault();
                this.digits[i - 1] = '';
                this.sync();
                this.focusBox(i - 1);
            } else if (event.key === 'ArrowLeft') {
                event.preventDefault();
                this.focusBox(i - 1);
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                this.focusBox(i + 1);
            }
        },
        paste(event) {
            const text = (event.clipboardData?.getData('text') ?? '').replace(/\D/g, '').slice(0, this.length);
            if (text === '') return;
            event.preventDefault();
            this.load(text);
            this.sync();
            this.focusBox(text.length);
            if (this.submitOnPaste && this.complete()) this.submit();
        },
    }"
    class="fi-fo-field"
>
    <x-filament-forms::field-wrapper :field="$field">
    <div @class(['flex gap-2', 'w-full' => $fill]) x-on:paste="paste($event)">
        @for ($i = 0; $i < $length; $i++)
            <x-filament::input.wrapper :class="$fill ? 'min-w-0 flex-1' : 'w-12'">
                <x-filament::input
                    type="text"
                    inputmode="numeric"
                    pattern="[0-9]"
                    maxlength="1"
                    :autocomplete="$i === 0 ? 'one-time-code' : 'off'"
                    data-code-digit
                    aria-label="Digit {{ $i + 1 }} of {{ $length }}"
                    class="h-14 px-0! text-center text-2xl!"
                    x-bind:value="digits[{{ $i }}]"
                    x-on:input="type({{ $i }}, $event)"
                    x-on:keydown="key({{ $i }}, $event)"
                    x-bind:disabled="verifying"
                    x-on:focus="$event.target.select()"
                />
            </x-filament::input.wrapper>
        @endfor
    </div>

        @if ($showVerifying)
        <p x-show="verifying" x-cloak role="status" class="mt-2 flex items-center gap-2 text-sm text-gray-500 dark:text-gray-400">
            <x-filament::loading-indicator class="h-4 w-4" />
            Verifying the code…
        </p>
        @endif
    </x-filament-forms::field-wrapper>
</div>
