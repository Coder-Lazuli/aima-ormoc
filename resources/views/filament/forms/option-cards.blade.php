{{--
    A choice out of a few, as cards. The radio inputs are real (keyboard, screen readers) and
    visually hidden; the card is their label. The choice stays in the browser until the form is
    submitted or Next is pressed.

    Variables:
      $cards     value => label, description?, icon?, disabled?, note?
      $centered  fixed-width cards, centred with a gap
      $square    narrower cards, close to square, centred with a gap
--}}
@php
    $statePath = $getStatePath();
@endphp

<div x-data="{ state: $wire.$entangle(@js($statePath), @js(isset($isLive) && $isLive())) }" class="fi-fo-field">
    <div @class(['flex flex-wrap gap-4', 'justify-center' => $centered || $square]) role="radiogroup" aria-label="{{ $getLabel() }}">
        @foreach ($cards as $value => $card)
            @php $disabled = (bool) ($card['disabled'] ?? false); @endphp

            <label
                @class([
                    'group relative flex max-w-full min-w-0 flex-col items-center gap-2 rounded-xl border border-gray-300 bg-white px-4 py-5 text-center dark:border-white/10 dark:bg-white/5',
                    'has-checked:border-primary-600 has-checked:ring-1 has-checked:ring-primary-600 dark:has-checked:border-primary-500 dark:has-checked:ring-primary-500',
                    'has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary-600 dark:has-focus-visible:outline-primary-500',
                    'flex-1 basis-44' => ! $centered && ! $square,
                    'w-60 flex-none' => $centered && ! $square,
                    'min-h-44 w-48 flex-none justify-center' => $square,
                    'cursor-pointer hover:bg-gray-50 dark:hover:bg-white/10' => ! $disabled,
                    'cursor-not-allowed bg-gray-50 dark:bg-white/5' => $disabled,
                ])
            >
                <input
                    type="radio"
                    class="sr-only"
                    name="{{ $statePath }}"
                    value="{{ $value }}"
                    x-model="state"
                    @disabled($disabled)
                >

                @if (($card['icon'] ?? null) instanceof \Illuminate\Contracts\Support\Htmlable)
                    <span class="size-8 shrink-0 text-gray-500 group-has-checked:text-primary-600 group-has-disabled:text-gray-400 dark:text-gray-400 dark:group-has-checked:text-primary-400 dark:group-has-disabled:text-gray-500 [&>svg]:size-full">{{ $card['icon'] }}</span>
                @elseif (filled($card['icon'] ?? null))
                    <x-filament::icon :icon="$card['icon']" class="size-8! shrink-0 text-gray-500 group-has-checked:text-primary-600 group-has-disabled:text-gray-400 dark:text-gray-400 dark:group-has-checked:text-primary-400 dark:group-has-disabled:text-gray-500" />
                @endif

                <span class="text-sm font-semibold text-gray-950 group-has-disabled:text-gray-500 dark:text-white dark:group-has-disabled:text-gray-400">{{ $card['label'] }}</span>

                @if (filled($card['description'] ?? null))
                    <span class="text-sm text-gray-600 group-has-disabled:text-gray-500 dark:text-gray-400">{{ $card['description'] }}</span>
                @endif

                @if (filled($card['note'] ?? null))
                    <x-filament::badge color="gray" size="sm">{{ $card['note'] }}</x-filament::badge>
                @endif
            </label>
        @endforeach
    </div>

    @error($statePath)
        <p class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
    @enderror
</div>
