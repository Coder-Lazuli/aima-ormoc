<div class="grid gap-6 [&_h4]:mb-2 [&_h4]:text-sm [&_h4]:font-semibold [&_dl]:grid [&_dl]:gap-x-6 [&_dl]:gap-y-1.5 [&_dl]:text-sm sm:[&_dl]:grid-cols-[max-content_minmax(0,1fr)] [&_dt]:text-gray-600 dark:[&_dt]:text-gray-400 [&_dd]:min-w-0 [&_dd]:break-words [&_dd]:font-medium [&_ul]:list-disc [&_ul]:pl-5 [&_ul]:text-sm">
    <section>
        <h4>{{ $existing ? 'Person (existing profile)' : 'Person (new profile)' }}</h4>
        <img src="{{ $avatar }}" alt="" width="64" height="64" class="mb-3 size-16 rounded-full object-cover">
        <dl>
            @foreach ($person as $label => $value)
                <dt>{{ $label }}</dt>
                <dd>{{ $value }}</dd>
            @endforeach
        </dl>
    </section>

    <section>
        <h4>Contact</h4>
        @if ($contacts !== [])
            <ul>
                @foreach ($contacts as $contact)
                    <li>{{ $contact }}</li>
                @endforeach
            </ul>
        @else
            <p class="text-sm text-gray-600 dark:text-gray-400">No contact entered yet.</p>
        @endif
    </section>

    <section>
        <h4>Attempt</h4>
        <dl>
            <dt>Came from</dt>
            <dd>{{ $source }}</dd>
            <dt>Began</dt>
            <dd>{{ $started }}</dd>
            <dt>Donation goes to</dt>
            <dd>{{ $target }}</dd>
            @foreach ($targetDetails ?? [] as $label => $value)
                <dt>{{ $label }}</dt>
                <dd>{{ $value }}</dd>
            @endforeach
        </dl>
        @if ($startedNote)
            <p class="mt-2 text-sm text-warning-700 dark:text-warning-400">{{ $startedNote }}</p>
        @endif
    </section>
</div>
