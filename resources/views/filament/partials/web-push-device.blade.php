<div
    wire:key="web-push-device"
    x-data="webPush({ wire: $wire, publicKey: @js(config('push.web.public_key')) })"
    class="flex flex-col gap-3"
>
    <p x-cloak x-show="state === 'unsupported'">
        This browser cannot receive push notifications. You can still read your notifications in the bell.
    </p>
    <p x-cloak x-show="state === 'blocked'">
        Notifications are blocked for this site in your browser's settings. Allow them there, then reload this page.
    </p>
    <p x-cloak x-show="state === 'on'">
        Push notifications are on for this browser. You will be told there is a new notification, and the Notifications page opens.
    </p>
    <p x-cloak x-show="state === 'off'">
        Push notifications are off for this browser. Turn them on to be told when there is a new notification, even with this site closed.
    </p>
    <p role="alert" x-cloak x-show="message" x-text="message"></p>

    <div x-cloak x-show="state === 'on' || state === 'off'">
        <x-filament::button
            color="gray"
            x-on:click="state === 'on' ? turnOff() : turnOn()"
            x-bind:disabled="busy"
            x-text="state === 'on' ? 'Turn off push on this browser' : 'Turn on push on this browser'"
        >
            Turn on push on this browser
        </x-filament::button>
    </div>
</div>
