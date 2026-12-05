{{--
    The choice of the batch the units of a batch go to (Move units): boxes with a black outline, about as wide as a request's in
    the request picker. The radio inputs are real (keyboard, screen readers) and visually hidden; the box is their label. The
    choice stays in the browser until Next is pressed. The batch's number and a request's number open their pages in a new tab,
    without choosing the box. The batch the units are in is shown but cannot be chosen: a badge covers it.

    Variables:
      $cards  list of: id, and for New Batch `new` and a label that says nothing more; for a batch its label, `url`, `current` (the
              batch the units are in now: not chosen, covered by a badge), `facility` (the display name of the facility it is for), `request` (when it is for a
              request: `short`, `url`, `type`), `stage` and `count`
--}}
@php
    $statePath = $getStatePath();
@endphp

<div x-data="{ state: $wire.$entangle(@js($statePath), false) }" class="fi-fo-field">
    <div class="flex flex-wrap gap-4" role="radiogroup" aria-label="Move to">
        @foreach ($cards as $card)
            @php $current = (bool) ($card['current'] ?? false); @endphp

            <label
                @class([
                    'group relative flex w-full flex-none flex-col gap-3 rounded-xl border-2 border-gray-950 bg-white p-4 text-start shadow-sm transition sm:w-72 dark:border-gray-200 dark:bg-gray-900',
                    'cursor-pointer hover:-translate-y-0.5 hover:shadow-md' => ! $current,
                    'cursor-not-allowed' => $current,
                    'has-checked:ring-4 has-checked:ring-primary-600/40 dark:has-checked:ring-primary-500/40',
                    'has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-primary-600 dark:has-focus-visible:outline-primary-500',
                ])
            >
                <input type="radio" class="sr-only" name="{{ $statePath }}" value="{{ $card['id'] }}" x-model="state" @disabled($current)>

                @if ($card['new'] ?? false)
                    {{-- New Batch says nothing more: what it is for is asked on the steps after. It is centred in its box, whatever the height of the row. --}}
                    <span class="flex min-h-24 flex-1 items-center justify-center text-center text-lg font-bold text-gray-950 dark:text-white">{{ $card['label'] }}</span>
                @else
                    <div @class(['grid gap-3', 'opacity-60' => $current])>
                    <div class="grid gap-1.5">
                        <a href="{{ $card['url'] }}" target="_blank" rel="noopener" x-on:click.stop
                            class="w-fit font-mono text-base font-bold text-gray-950 underline decoration-gray-400 underline-offset-2 hover:text-primary-600 hover:decoration-primary-600 dark:text-white dark:hover:text-primary-400">{{ $card['label'] }}</a>
                    </div>

                    {{-- What it is for: the request, laid out, or the facility. --}}
                    @if ($card['request'] ?? null)
                        <div class="grid gap-2 rounded-lg bg-gray-50 p-3 ring-1 ring-gray-950/10 dark:bg-white/5 dark:ring-white/15">
                            <div class="flex items-center justify-between gap-2">
                                <span class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <x-filament::icon icon="heroicon-o-clipboard-document-list" class="size-4 shrink-0" />
                                    Request
                                </span>
                                <x-filament::badge color="gray" size="sm">{{ $card['request']['type'] }}</x-filament::badge>
                            </div>

                            <a href="{{ $card['request']['url'] }}" target="_blank" rel="noopener" x-on:click.stop
                                class="w-fit font-mono text-sm font-semibold text-gray-950 underline decoration-gray-400 underline-offset-2 hover:text-primary-600 hover:decoration-primary-600 dark:text-white dark:hover:text-primary-400">{{ $card['request']['short'] }}</a>

                            <span class="break-words text-sm text-gray-700 dark:text-gray-300">{{ $card['facility'] }}</span>
                        </div>
                    @else
                        <div class="grid gap-1 rounded-lg bg-gray-50 p-3 ring-1 ring-gray-950/10 dark:bg-white/5 dark:ring-white/15">
                            <span class="flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <x-filament::icon icon="heroicon-o-building-office-2" class="size-4 shrink-0" />
                                For
                            </span>
                            <span class="break-words text-sm text-gray-700 dark:text-gray-300">{{ $card['facility'] }}</span>
                        </div>
                    @endif

                    <div class="flex flex-wrap items-center gap-2 border-t border-gray-200 pt-3 dark:border-white/10">
                        <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $card['count'] }} {{ $card['count'] === 1 ? 'unit' : 'units' }}</span>
                        <x-filament::badge color="gray" size="sm">{{ $card['stage'] }}</x-filament::badge>
                    </div>
                    </div>

                    {{-- The batch the units are in covers itself with a badge; the links under it still work. --}}
                    @if ($current)
                        <span class="pointer-events-none absolute inset-0 flex items-center justify-center rounded-xl bg-white/50 dark:bg-gray-900/50">
                            <x-filament::badge color="primary" size="lg">Current batch</x-filament::badge>
                        </span>
                    @endif
                @endif
            </label>
        @endforeach
    </div>

    @error($statePath)
        <p class="mt-2 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
    @enderror
</div>
