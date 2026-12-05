{{--
    The Scan window (B160) and the \ key (the / key is the header search's, B168). Plain markup, not a Livewire component, so the key opens the window at once with nothing
    sent to the server; only the code is sent, to the Scan route, which says the page to open, that a DIN needs its product code, or
    that nothing was found.

    The key opens it from any page where no field has the focus, so a backslash still types in a box and a scanner's characters going
    into one are never taken; with Ctrl, Alt or Meta held it is left to the browser. It is matched by the character. A window that
    is open already is left alone.
--}}
@if (\Filament\Facades\Filament::getTenant() !== null && \Filament\Facades\Filament::auth()->user()?->bsfStaffAccount !== null)
    <div
        x-data="{
            code: '',
            product: '',
            needsProduct: false,
            message: '',
            busy: false,
            open() {
                this.$dispatch('open-modal', { id: 'universal-scan' });
            },
            // A fresh window each time it opens, with the focus on the code.
            opened() {
                this.code = '';
                this.product = '';
                this.needsProduct = false;
                this.message = '';
                this.$nextTick(() => this.$refs.code?.focus());
            },
            async submit() {
                if (this.busy) return;

                if (this.code.trim() === '') {
                    this.message = 'Enter or scan a code.';
                    return;
                }

                if (this.needsProduct && this.product.trim() === '') {
                    this.message = 'Enter the product code.';
                    return;
                }

                this.busy = true;
                this.message = '';

                try {
                    const response = await fetch(@js(route('filament.facility.scan', ['tenant' => \Filament\Facades\Filament::getTenant()])), {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({ code: this.code.trim(), product_code: this.needsProduct ? this.product.trim() : null }),
                    });

                    if (!response.ok) throw new Error('scan failed');

                    const result = await response.json();

                    if (result.outcome === 'found') {
                        window.Livewire?.navigate ? window.Livewire.navigate(result.url) : window.location.assign(result.url);
                    } else if (result.outcome === 'needs_product') {
                        // The number is a DIN: a DIN alone does not name one unit.
                        this.needsProduct = true;
                        this.$nextTick(() => this.$refs.product?.focus());
                    } else {
                        // The window stays open for the next scan.
                        this.message = 'Nothing found: this facility has no donor, request, batch or unit with that code.';
                        this.needsProduct = false;
                        this.product = '';
                        this.$nextTick(() => this.$refs.code?.select());
                    }
                } catch {
                    this.message = 'The code could not be checked. Try again.';
                } finally {
                    this.busy = false;
                }
            },
        }"
        x-on:x-modal-opened.document="if ($event.detail.id === 'universal-scan') opened()"
        x-on:keydown.window="
            if ($event.key !== '\\' || $event.ctrlKey || $event.altKey || $event.metaKey || $event.isComposing) return;
            const target = $event.target;
            if (target instanceof Element && target.closest('input, textarea, select, [contenteditable]:not([contenteditable=false]), .fi-modal')) return;
            $event.preventDefault();
            open();
        "
    >
        <x-filament::modal id="universal-scan" width="md">
            <x-slot name="heading">Scan a code</x-slot>
            <x-slot name="description">A donor, blood request, batch or unit code, or a unit's outside number. Press \ on any page to open this window.</x-slot>

            <form class="grid gap-4" x-on:submit.prevent="submit()">
                <x-filament::input.wrapper>
                    <x-filament::input
                        type="text"
                        x-model="code"
                        x-ref="code"
                        aria-label="Code"
                        placeholder="Scan or type the code"
                        maxlength="255"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        x-on:input="needsProduct = false; product = ''; message = ''"
                    />
                </x-filament::input.wrapper>

                {{-- Only once the code is a DIN: a DIN alone does not name one unit. --}}
                <div class="grid gap-1" x-show="needsProduct" x-cloak>
                    <p class="text-sm text-gray-600 dark:text-gray-400">That is a DIN: enter the product code printed with it.</p>
                    <x-filament::input.wrapper>
                        <x-filament::input
                            type="text"
                            x-model="product"
                            x-ref="product"
                            aria-label="Product code"
                            placeholder="Product code"
                            maxlength="32"
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                        />
                    </x-filament::input.wrapper>
                </div>

                <p role="alert" class="text-sm text-danger-600 dark:text-danger-400" x-show="message" x-text="message" x-cloak></p>

                <div class="flex justify-end">
                    <x-filament::button type="submit" x-bind:disabled="busy">Open</x-filament::button>
                </div>
            </form>
        </x-filament::modal>
    </div>
@endif
