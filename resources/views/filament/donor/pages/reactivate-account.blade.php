{{--
    R2.1: shown to a donor who deactivated their own account and has signed in.
    Nothing is reactivated by signing in; this is the explicit confirmation.
--}}
<div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem;">
    <x-filament::button wire:click.throttle.1000ms="reactivate" wire:loading.attr="disabled" wire:target="reactivate">
        Reactivate donor access
    </x-filament::button>

    <form method="POST" action="{{ filament()->getLogoutUrl() }}" x-on:submit="$el.querySelector('button').disabled = true">
        @csrf

        <x-filament::button type="submit" color="gray" outlined>
            Sign out
        </x-filament::button>
    </form>
</div>
