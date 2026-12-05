@php
    $person = $getRecord();
    $standing = $person->standing();
@endphp

{{--
    A listed person's card, laid out like the account page's person card (accounts/person-card): the summary beside
    the tabs, without a picture. A person on the list has no profile of their own, so the card reads the entry. Physicians, other
    personnel and patients all use it: any record with a name and a standing (Active, Blocked or Profile blocked).
--}}
<x-filament::section data-person-card class="overflow-hidden [&>.fi-section-content-ctn>.fi-section-content]:p-0!">
    <div class="grid min-w-0 grid-cols-1 lg:grid-cols-[minmax(16rem,2fr)_minmax(0,5fr)]">
        <aside aria-label="Person summary"
            class="border-b border-gray-200 bg-gray-50/70 px-6 py-8 sm:px-8 lg:border-e lg:border-b-0 lg:py-10 dark:border-white/10 dark:bg-gray-950/35">
            <div class="flex flex-col items-center gap-5 text-center">
                <h3 class="max-w-full text-2xl font-semibold wrap-break-word text-gray-950 dark:text-white">
                    {{ $person->name }}
                </h3>

                <x-filament::badge :color="$standing === 'Active' ? 'success' : 'warning'" :icon="$standing === 'Active'
                    ? \Filament\Support\Icons\Heroicon::OutlinedCheckCircle
                    : \Filament\Support\Icons\Heroicon::OutlinedNoSymbol">
                    {{ $standing }}
                </x-filament::badge>
            </div>

            <div class="mt-7 min-w-0 border-t border-gray-200 pt-6 text-sm dark:border-white/10 [&_.fi-in-text-item]:wrap-anywhere">
                {{ $getChildSchema('summary') }}
            </div>
        </aside>

        <div class="min-w-0 p-6 sm:p-8 lg:p-10">
            {{ $getChildSchema() }}
        </div>
    </div>
</x-filament::section>
