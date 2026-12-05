@if ($timeline === [])
    <p>No visit updates recorded.</p>
@else
    <ol aria-label="Visit timeline" class="list-decimal space-y-3 ps-5">
        @foreach ($timeline as $entry)
            <li>
                <p>{{ $entry['description'] }}</p>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $entry['occured_at'] }}</p>
            </li>
        @endforeach
    </ol>
@endif
