{{--
    One blood request as a clipboard: a brown board, a sheet of paper on it and a flat metal clip across the top edge, as wide as
    a third of the board. The sheet holds a button (the card, which the picker gives its own click, disabled and
    pressed bindings) and, under it, a footer that may hold a link; a link cannot sit inside a button, so the footer
    is the button's sibling and clicking it chooses nothing.

    The board follows the picker's state through two Alpine expressions: `pressed` (this card is the chosen one) and
    `faded` (it cannot be chosen). A chosen clipboard takes the primary colour; one that cannot be chosen is faded.

    A `passive` clipboard is only shown (the Review step): not a button, so nothing in it can be chosen.

    A chosen clipboard has an X at its corner (`remove`, the Alpine expression that takes the choice back, and
    `removeLabel`, the expression for its label); choosing it again does nothing.

    The slot is the card's content, drawn by the picker (an Alpine `card`); the `footer` slot is the line under it.
--}}
@props(['pressed' => 'false', 'faded' => 'false', 'remove' => null, 'removeLabel' => "'Remove'", 'passive' => false])
<div x-bind:data-chosen="{{ $pressed }}" x-bind:data-faded="{{ $faded }}" class="group relative flex h-full w-full flex-col rounded-lg border border-[#7a5230] bg-[#a47148] px-2.5 pb-2.5 pt-7 shadow-sm transition not-data-[faded=true]:hover:-translate-y-0.5 not-data-[faded=true]:hover:shadow-md data-[faded=true]:opacity-60 data-[chosen=true]:border-primary-600 data-[chosen=true]:ring-2 data-[chosen=true]:ring-primary-600 dark:border-[#3f2c1a] dark:bg-[#5c4129] dark:data-[chosen=true]:border-primary-500 dark:data-[chosen=true]:ring-primary-500">
    <span aria-hidden="true" class="absolute -top-2 left-1/2 z-10 h-8 w-2/5 min-w-20 max-w-40 -translate-x-1/2 rounded-t-lg rounded-b-sm border border-gray-500 bg-gray-300 shadow-md group-data-[chosen=true]:border-primary-700 group-data-[chosen=true]:bg-primary-400 dark:border-gray-500 dark:bg-gray-500 dark:group-data-[chosen=true]:border-primary-400 dark:group-data-[chosen=true]:bg-primary-500">
        <span class="absolute left-1/2 top-2 h-2.5 w-1/3 -translate-x-1/2 rounded-full bg-gray-600/50 shadow-inner dark:bg-gray-900/60"></span>
    </span>
    @if ($remove)
        <button type="button" x-show="{{ $pressed }}" x-on:click="{{ $remove }}" x-bind:aria-label="{{ $removeLabel }}" x-cloak
            class="absolute -right-2 -top-2 z-20 flex size-6 items-center justify-center rounded-full bg-primary-600 text-white shadow ring-1 ring-primary-800/30 hover:bg-primary-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-950 dark:focus-visible:outline-white">
            <x-filament::icon icon="heroicon-m-x-mark" class="size-4" />
        </button>
    @endif
    <div class="flex w-full flex-1 flex-col rounded-sm bg-white shadow-inner ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        @if ($passive)
            <div class="flex w-full flex-1 flex-col gap-1.5 px-3.5 pb-2 pt-4 text-start">
                {{ $slot }}
            </div>
        @else
            <button type="button" {{ $attributes->class([
                'flex w-full flex-1 flex-col gap-1.5 rounded-t-sm px-3.5 pb-2 pt-4 text-start',
                'enabled:hover:bg-gray-50 dark:enabled:hover:bg-white/5',
                'focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary-600 dark:focus-visible:outline-primary-500',
                'disabled:cursor-not-allowed',
            ]) }}>
                {{ $slot }}
            </button>
        @endif
        <div class="mx-3.5 border-t border-dashed border-gray-300 pb-3 pt-1.5 text-center text-xs text-gray-500 dark:border-white/20 dark:text-gray-400">
            {{ $footer }}
        </div>
    </div>
</div>
