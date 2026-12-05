{{--
    "Send code" for step 1 of the Verify contact form. It carries no countdown: which contact is
    picked is only known when it is pressed, so the server decides then, sending a code or, when
    one is already live for that contact, just moving on to entering it.
--}}
<div x-data="{ sending: false }" class="flex items-start">
    <x-filament::button
        type="button"
        color="primary"
        icon="heroicon-o-paper-airplane"
        x-bind:disabled="sending"
        x-on:click="sending = true; try { await $wire.sendVerifyCode() } finally { sending = false }"
    >
        Send code
    </x-filament::button>
</div>
