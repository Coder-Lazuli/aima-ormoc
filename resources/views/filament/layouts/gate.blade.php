{{--
    Gate layout for the first-login screens (forced password change, Terms
    acceptance).

    A trimmed copy of filament-panels::components.layout.simple that omits the
    database-notifications trigger. Filament renders that trigger whenever the
    panel has database notifications enabled, and it is declared panel-wide —
    there is no per-page hook for it — so the only way to drop it on these two
    screens is to not use that layout view.

    A user sitting on a gate has not been let into the panel yet, so the
    notification bell is not actionable there: it would show events about an
    account they have not finished unlocking, and on the Terms screen it pulls
    attention away from the one thing they are being asked to do. The user menu
    stays, since signing out (and switching theme) is exactly what someone
    stuck on a gate needs.

    Everything else — max width handling, render hooks, skip link, the simple
    main container — is kept identical to the vendor layout so these screens
    look the same as before apart from the missing bell.
--}}
@props([
    'after' => null,
    'heading' => null,
    'subheading' => null,
])

@php
    use App\Filament\GateUserMenu;
    use Filament\Support\Enums\Width;
    use Filament\Support\Facades\FilamentView;
    use Filament\View\PanelsRenderHook;

    $livewire ??= null;

    $renderHookScopes = $livewire?->getRenderHookScopes();
    $maxContentWidth ??= (filament()->getSimplePageMaxContentWidth() ?? Width::Large);

    if (is_string($maxContentWidth)) {
        $maxContentWidth = Width::tryFrom($maxContentWidth) ?? $maxContentWidth;
    }
@endphp

<x-filament-panels::layout.base :livewire="$livewire">
    <div class="fi-simple-layout">
        @if (($hasTopbar ?? true) && filament()->auth()->check())
            <a href="#fi-main-content" class="fi-skip-link fi-sr-only">
                {{ __('filament-panels::layout.skip_to_content.label') }}
            </a>
        @endif

        {{ FilamentView::renderHook(PanelsRenderHook::SIMPLE_LAYOUT_START, scopes: $renderHookScopes) }}

        @if (($hasTopbar ?? true) && filament()->auth()->check())
            <div class="fi-simple-layout-header">
                {{-- Deliberately no database notifications trigger here; see the
                     note at the top of this file. The user menu follows so the
                     theme switcher and sign out remain available. --}}

                @if (filament()->hasUserMenu())
                    @livewire(GateUserMenu::class)
                @endif
            </div>
        @endif

        <div class="fi-simple-main-ctn">
            <main
                id="fi-main-content"
                tabindex="-1"
                @class([
                    'fi-simple-main',
                    ($maxContentWidth instanceof Width) ? "fi-width-{$maxContentWidth->value}" : $maxContentWidth,
                ])
            >
                {{ $slot }}
            </main>
        </div>

        {{ FilamentView::renderHook(PanelsRenderHook::FOOTER, scopes: $renderHookScopes) }}

        {{ FilamentView::renderHook(PanelsRenderHook::SIMPLE_LAYOUT_END, scopes: $renderHookScopes) }}
    </div>
</x-filament-panels::layout.base>
