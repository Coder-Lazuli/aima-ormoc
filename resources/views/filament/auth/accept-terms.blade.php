{{-- page.simple pairs with the simple layout set in AcceptTerms::$layout,
     matching the forced password-change gate: no sidebar, no panel navigation,
     only the user menu. The full page component would re-introduce the chrome. --}}
<x-filament-panels::page.simple>
    {{-- The document is rendered from docs/terms-and-conditions.md by
         TermsDocument::html(). `fi-prose` is Filament's own prose skin (the
         same one TextEntry and the rich editor use), so headings, lists,
         tables, blockquotes and links pick up the panel's colours in both
         light and dark mode without duplicating any of that here. The
         utilities add the card and sticky consent bar. Ancestor variants
         top-align the simple layout and smooth in-page shortcuts, with the
         reduced-motion preference respected. --}}
    <div class="terms-consent flex flex-col gap-4 max-sm:gap-0 [.fi-simple-main-ctn:has(&)]:items-start [html:has(&)]:scroll-smooth [html:has(&)]:motion-reduce:scroll-auto">
        <div class="terms-consent__document fi-prose rounded-lg border border-gray-200 bg-white p-6 dark:border-gray-700 dark:bg-gray-900 max-sm:rounded-b-none max-sm:border-b-0 max-sm:p-4 [&.fi-prose]:text-base [&.fi-prose]:leading-[1.65] [&>:first-child]:mt-0 [&>:last-child]:mb-0 [&_table]:block [&_table]:w-max [&_table]:max-w-full [&_table]:overflow-x-auto [&_:is(h1,h2,h3,h4,h5,h6)[id]]:scroll-mt-16 max-sm:[&_:is(h1,h2,h3,h4,h5,h6)[id]]:scroll-mt-20">
            {!! $this->getTermsHtml() !!}
        </div>

        {{-- $this->content renders the form. The "Continue" button is rendered
             below as plain HTML rather than a Filament Action, because a Filament
             Action button carries x-data="filamentFormButton" and
             x-bind:disabled="isProcessing"; Alpine re-evaluates that binding and
             overwrites any disabled state set by plain JS, so the button would
             never follow the checkbox. A plain button has no such binding, so
             vanilla JS is the only thing touching its disabled state.

             It is a real submit button for #acceptTermsForm, whose
             wire:submit="accept" routes to AcceptTerms::accept(). --}}
        <div class="terms-consent__actions sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-4 rounded-lg border border-gray-200 bg-white px-4 py-3 shadow-[0_-1px_2px_0_rgb(0_0_0_/_0.05)] dark:border-gray-700 dark:bg-gray-900 max-sm:flex-col max-sm:items-stretch max-sm:rounded-t-none">
            <div class="terms-consent__form min-w-0 flex-[1_1_18rem]">
                {{ $this->content }}
            </div>

            <div class="fi-form-actions justify-start max-sm:justify-stretch">
                <button type="submit" form="acceptTermsForm" id="acceptTermsContinue" class="fi-btn fi-color-primary enabled:bg-(--primary-500) enabled:ring-(--primary-500) enabled:hover:bg-[color-mix(in_oklab,var(--primary-500)_90%,black)] max-sm:w-full"
                    disabled>
                    Continue
                </button>
            </div>
        </div>
    </div>

    {{-- Instant scroll/checkbox/button sync — front end only, no framework involved.

         The checkbox can be ticked once the end of the document has been reached,
         and Continue can be pressed once the box is ticked. Reaching the end is
         remembered: scrolling back up to read again does not take the box away.

         The button is a plain <button> with no Alpine bindings, so this script
         is the only thing that writes its disabled attribute. The checkbox is
         Livewire's, so a re-render (a refused submit) can put its attribute back;
         both are watched and set again.

         No backend round trip: the checkbox is NOT ->live(), so its wire:model
         is deferred and nothing is sent until the form is actually submitted.

         The backend remains the real gate for agreement. accept() calls
         $this->form->validate() and the 'accepted' rule rejects an unticked box, so
         termsconditions_consented is never set without agreement — the disabled
         states are a convenience, not the enforcement. Scrolling is only
         something the browser can know, so it is not enforced on the server. --}}
    <script>
        (function() {
            const checkbox = document.getElementById('acceptTermsCheckbox')
            const button = document.getElementById('acceptTermsContinue')

            if (!checkbox || !button) {
                return
            }

            let reachedEnd = false

            // The page itself scrolls (the document has no scroll region of its own). A few pixels of
            // slack, since the scroll position is fractional on zoomed or high-density screens.
            const atBottom = function() {
                const page = document.documentElement

                return window.innerHeight + window.scrollY >= page.scrollHeight - 4
            }

            const sync = function() {
                reachedEnd = reachedEnd || atBottom()

                // A box restored as ticked before the end was reached is cleared, so the model follows.
                if (!reachedEnd && checkbox.checked) {
                    checkbox.checked = false
                    checkbox.dispatchEvent(new Event('input', { bubbles: true }))
                }

                if (checkbox.disabled === reachedEnd) {
                    checkbox.disabled = !reachedEnd
                }

                if (button.disabled === checkbox.checked) {
                    button.disabled = !checkbox.checked
                }
            }

            checkbox.addEventListener('change', sync)
            window.addEventListener('scroll', sync, {
                passive: true
            })
            window.addEventListener('resize', sync)

            const watch = new MutationObserver(sync)
            watch.observe(checkbox, { attributes: true, attributeFilter: ['disabled', 'checked'] })
            watch.observe(button, { attributes: true, attributeFilter: ['disabled'] })

            // Initial state: a document that already fits the screen has been reached.
            sync()
        })()
    </script>
</x-filament-panels::page.simple>
