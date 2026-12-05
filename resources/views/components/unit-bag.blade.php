{{--
    One blood unit as a bag: a red body with a white label over it, holding what staff read of the unit. The label holds a
    button (the unit, which the list gives its own click and disabled bindings) and, under it, a footer that may hold a
    link; a link cannot sit inside a button, so the footer is the button's sibling and clicking it adds or takes out nothing.

    An added bag is `passive` (not a button: clicking it does nothing) and has an X at its corner (`remove`, the Alpine
    expression that takes the unit out, `removeIf`, the expression that says when it is shown (a locked unit has none), and
    `removeLabel`, the expression for its label).

    The bag follows the list's state through one Alpine expression, `faded`: a unit that cannot be added is faded, and says
    why on its label.

    The slot is the button's content and the `footer` slot the line under it, both drawn by the list (an Alpine `card`).
--}}
@props(['faded' => 'false', 'remove' => null, 'removeIf' => 'true', 'removeLabel' => "'Remove'", 'passive' => false])
<div x-bind:data-faded="{{ $faded }}" class="group relative flex h-full w-full flex-col rounded-2xl bg-red-700 p-2 shadow-sm ring-1 ring-red-950/20 transition not-data-[faded=true]:hover:-translate-y-0.5 not-data-[faded=true]:hover:bg-red-600 not-data-[faded=true]:hover:shadow-md data-[faded=true]:opacity-60 dark:bg-red-800 dark:not-data-[faded=true]:hover:bg-red-700">
    @if ($remove)
        <button type="button" x-show="{{ $removeIf }}" x-on:click="{{ $remove }}" x-bind:aria-label="{{ $removeLabel }}" x-cloak
            class="absolute -right-2 -top-2 z-20 flex size-6 items-center justify-center rounded-full bg-white text-red-700 shadow ring-1 ring-red-950/30 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-950 dark:focus-visible:outline-white">
            <x-filament::icon icon="heroicon-m-x-mark" class="size-4" />
        </button>
    @endif
    <div class="flex w-full flex-1 flex-col overflow-hidden rounded-md bg-white text-gray-950 shadow-inner">
        @if ($passive)
            <div class="flex w-full flex-1 flex-col items-center justify-center gap-0.5 px-2 py-2.5 text-center">
                {{ $slot }}
            </div>
        @else
            <button type="button" {{ $attributes->class([
                'flex w-full flex-1 flex-col items-center justify-center gap-0.5 px-2 py-2.5 text-center',
                'focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-gray-950',
                'disabled:cursor-not-allowed',
            ]) }}>
                {{ $slot }}
            </button>
        @endif
        <div class="border-t border-dashed border-gray-300 px-2 py-1 text-center text-xs text-gray-950">
            {{ $footer }}
        </div>
    </div>
</div>
