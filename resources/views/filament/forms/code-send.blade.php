{{--
    "Send code to the contact" with a countdown, shared by the registration wizard's claim section
    and the replace-contact form.

    The cooldown on sending a new code is the live code's own lifetime, so the screen counts the
    time left down itself and turns the button back on when it reaches zero. That is done in the
    browser, with no request, because a button whose disabled state was decided at render stays
    disabled until something else makes the page render again. The server still refuses a send
    before the code really expires, so nothing is weakened.

    Variables:
      $expiresAt  the live code's expiry (a Carbon), or null when no code is live
      $proven     true once the code was verified: nothing more to send
      $method     the Livewire method that sends the code
      $idleMessage what to say when no code is live
      $sentMessage optional: what to say while a code is live, before the countdown
--}}
@php
    $secondsLeft = $expiresAt === null ? 0 : max(0, $expiresAt->getTimestamp() - now()->getTimestamp());
@endphp

@unless ($proven)
    <div
        {{-- A new code starts a new countdown. --}}
        wire:key="code-send-{{ $expiresAt?->getTimestamp() ?? 'none' }}"
        x-data="{
            left: {{ $secondsLeft }},
            sending: false,
            init() {
                if (this.left <= 0) return;

                const timer = setInterval(() => {
                    this.left = Math.max(0, this.left - 1);
                    if (this.left === 0) clearInterval(timer);
                }, 1000);
            },
            clock() {
                return Math.floor(this.left / 60) + ':' + String(this.left % 60).padStart(2, '0');
            },
        }"
        class="flex flex-col items-start gap-3"
    >
        <p class="m-0 text-sm text-gray-600 dark:text-gray-300">
            <span x-show="left > 0">{{ $sentMessage ?? 'A code was sent. The person may already have it: enter it below.' }} You can send a new one in <strong x-text="clock()"></strong>.</span>
            <span x-show="left === 0">{{ $idleMessage }}</span>
        </p>

        <x-filament::button
            type="button"
            color="primary"
            icon="heroicon-o-paper-airplane"
            x-bind:disabled="left > 0 || sending"
            x-on:click="sending = true; try { await $wire.{{ $method }}() } finally { sending = false }"
        >
            Send code to the contact
        </x-filament::button>
    </div>
@endunless
