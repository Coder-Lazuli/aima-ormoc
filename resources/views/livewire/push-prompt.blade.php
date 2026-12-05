<div>
    @if ($offered)
        {{-- Hidden until the page knows this browser can be pushed to and has not been blocked or turned on. --}}
        <div
            wire:key="push-prompt"
            x-data="webPush({ wire: $wire, publicKey: @js(config('push.web.public_key')) })"
            x-cloak
            x-show="state === 'off'"
            role="region"
            aria-label="Notifications on this browser"
            class="mb-4"
        >
            <x-filament::section compact>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="flex-1">
                        Be told on this browser when there is a new notification, even with this site closed.
                    </p>

                    <div class="flex items-center gap-2">
                        <x-filament::button x-on:click="turnOn()" x-bind:disabled="busy">
                            Turn on notifications
                        </x-filament::button>

                        <x-filament::icon-button
                            :icon="\Filament\Support\Icons\Heroicon::XMark"
                            label="Not now"
                            color="gray"
                            x-on:click="$wire.dismiss()"
                            x-bind:disabled="busy"
                        />
                    </div>
                </div>

                <p role="alert" x-cloak x-show="message" x-text="message"></p>
            </x-filament::section>
        </div>
    @endif
</div>
