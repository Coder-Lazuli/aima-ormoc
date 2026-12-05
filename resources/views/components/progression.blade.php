{{--
    A record's progression as a vertical queue, shared by every page that shows one (a donation attempt's stages now).

    Presentational only. Props: $steps, a list of App\Support\Progression\ProgressionStep; $outcome, how the record ended
    (label, icon, color) or null while it is still going; $label, what the list is called for a screen reader. A step with an
    anchor links to the place on this page that holds its record (the browser scrolls there, no request); the others are text.
--}}
@props(['steps', 'outcome' => null, 'label' => 'Progression'])

<div class="space-y-4">
    <ol class="stage-queue" role="list" aria-label="{{ $label }}">
        @foreach ($steps as $step)
            @php
                $state = $step->state;
                $muted = $state->isMuted();
                $icon = $state->icon();
            @endphp

            <li class="relative flex gap-3 pb-5 last:pb-0" @if ($state === \App\Support\Progression\ProgressionState::Current) aria-current="step" @endif>
                @if (!$loop->last)
                    <span aria-hidden="true"
                        class="absolute top-7 bottom-1 start-2.5 w-px bg-gray-200 dark:bg-white/10"></span>
                @endif

                <span aria-hidden="true" class="flex h-6 w-5 shrink-0 items-center justify-center">
                    @if ($icon !== null)
                        <x-filament::icon :icon="$icon" :size="\Filament\Support\Enums\IconSize::Medium" @class([
                            'text-success-600 dark:text-success-400' => $state === \App\Support\Progression\ProgressionState::Done,
                            'text-info-600 dark:text-info-400' => $state === \App\Support\Progression\ProgressionState::Current,
                        ]) />
                    @else
                        <span class="size-2.5 rounded-full border border-gray-400 dark:border-gray-500"></span>
                    @endif
                </span>

                <div class="min-w-0 flex-1 text-sm/6">
                    @if ($step->anchor !== null)
                        <a class="rounded-sm font-medium hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 dark:focus-visible:outline-primary-400"
                            href="#{{ $step->anchor }}"
                            x-on:click.prevent="
                                const target = document.getElementById(@js($step->anchor));
                                target?.closest('[role=tabpanel]')?.dispatchEvent(new CustomEvent('expand'));
                                $nextTick(() => target?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' }));
                            ">{{ $step->label }}</a>
                    @else
                        <span @class([
                            'font-medium text-gray-600 dark:text-gray-300' => $muted,
                            'font-semibold text-gray-950 dark:text-white' => !$muted,
                        ])>{{ $step->label }}</span>
                    @endif

                    @if (filled($step->note))
                        <span class="block text-sm/6 text-gray-500 dark:text-gray-400">{{ $step->note }}</span>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>

    @if ($outcome !== null)
        <div class="flex items-center gap-2">
            <span class="text-sm text-gray-500 dark:text-gray-400">Outcome</span>

            <x-filament::badge :color="$outcome['color']" :icon="$outcome['icon']" :size="\Filament\Support\Enums\Size::Small">
                {{ $outcome['label'] }}
            </x-filament::badge>
        </div>
    @endif
</div>
