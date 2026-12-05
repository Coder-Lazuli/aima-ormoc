<div class="account-review grid gap-6">
    <section>
        <h4 class="mb-2 text-sm font-semibold">{{ $existing ? 'Person (existing profile)' : 'Person (new profile)' }}</h4>
        <img src="{{ $avatar }}" alt="" width="64" height="64" class="mb-3 rounded-full">
        <dl class="grid grid-cols-[max-content_1fr] gap-x-6 gap-y-1.5 text-sm">
            @foreach ($person as $label => $value)
                <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                <dd class="m-0 min-w-0 font-medium wrap-break-word">{{ $value }}</dd>
            @endforeach
        </dl>
    </section>

    <section>
        <h4 class="mb-2 text-sm font-semibold">Contact</h4>
        @if ($contact)
            <dl class="grid grid-cols-[max-content_1fr] gap-x-6 gap-y-1.5 text-sm">
                <dt class="text-gray-500 dark:text-gray-400">{{ $contact['kind'] }}</dt>
                <dd class="m-0 min-w-0 font-medium wrap-break-word">{{ $contact['value'] }}</dd>
            </dl>
            <p class="account-review-note text-sm text-gray-500 dark:text-gray-400">Stays unverified until its owner proves it with a one-time code.</p>
            @if ($conflict)
                <p class="account-review-note text-sm text-gray-500 dark:text-gray-400">{{ $conflict }}</p>
            @endif
        @else
            <p class="account-review-note text-sm text-gray-500 dark:text-gray-400">No valid contact entered yet.</p>
        @endif
    </section>

    <section>
        <h4 class="mb-2 text-sm font-semibold">Access to grant</h4>
        @if ($access !== [])
            <ul class="m-0 pl-5 text-sm">
                @foreach ($access as $label)
                    <li>{{ $label }}</li>
                @endforeach
            </ul>
        @else
            <p class="account-review-note text-sm text-gray-500 dark:text-gray-400">No access selected yet.</p>
        @endif
    </section>

    <p class="account-review-note text-sm text-gray-500 dark:text-gray-400">
        @if ($contact)
            Creating the user sends a password reset link to {{ $contact['value'] }}. The person opens it and chooses their own password, so nobody else ever knows it. The link works once and expires in {{ config('account-links.activation_hours') }} hours.
        @else
            Creating the user sends a password reset link to the contact. The person chooses their own password.
        @endif
    </p>
</div>
