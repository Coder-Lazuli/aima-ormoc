<x-filament-panels::page>
    @if ($this->result)
        <x-filament::section
            heading="User created"
            icon="heroicon-o-check-circle"
            icon-color="success"
        >
            <dl class="grid gap-4 sm:grid-cols-2">
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Name</dt>
                    <dd class="font-medium">{{ $this->result['name'] }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Contact</dt>
                    <dd class="font-medium">{{ $this->result['contact'] }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">Access granted</dt>
                    <dd class="mt-1 flex flex-wrap gap-2">
                        @foreach ($this->result['access'] as $label)
                            <x-filament::badge color="gray">{{ $label }}</x-filament::badge>
                        @endforeach
                    </dd>
                </div>
            </dl>

            @if ($this->result['link_sent'])
                <div class="mt-6 rounded-lg border border-success-300 bg-success-50 p-4 dark:border-success-500/40 dark:bg-success-500/10" data-testid="activation-link-sent">
                    <p class="text-sm font-medium">Password reset link sent to {{ $this->result['contact'] }}</p>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                        {{ $this->result['name'] }} opens it and chooses their own password; nobody else ever knows it.
                        The link works once and expires in {{ $this->result['link_hours'] }} hours.
                    </p>
                </div>
            @elseif ($this->result['by_code'])
                <div class="mt-6 rounded-lg border border-gray-300 bg-gray-50 p-4 dark:border-white/20 dark:bg-white/5" data-testid="activation-code-only">
                    <p class="text-sm font-medium">No link is sent to a mobile number</p>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                        Nothing was sent to {{ $this->result['contact'] }}. Ask {{ $this->result['name'] }} to open Forgot password on the sign-in page and enter this number:
                        a 6-digit code is texted to them, and they use it to choose their own password. The code works for {{ $this->result['code_minutes'] }} minutes.
                    </p>
                </div>
            @else
                <div class="mt-6 rounded-lg border border-danger-300 bg-danger-50 p-4 dark:border-danger-500/40 dark:bg-danger-500/10" data-testid="activation-link-failed">
                    <p class="text-sm font-medium">The user was created, but the password reset link could not be sent</p>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                        Open the Accounts list and use "Send password reset link" on this user.
                    </p>
                </div>
            @endif
            <div class="mt-6 flex gap-3">
                <x-filament::button wire:click="registerAnother" color="gray">Add another user</x-filament::button>
                <x-filament::button tag="a" :href="$this->doneUrl()">Done</x-filament::button>
            </div>
        </x-filament::section>
    @else
        {{ $this->form }}
    @endif
</x-filament-panels::page>
