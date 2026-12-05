{{--
    The Change target review: where the donation goes now, where it will go, and why.

    Variables:
      $from     the target the donation has now, in words
      $to       the new target's name
      $details  what the new target adds (label => value)
      $reason   the reason given
      $warning  a line to read before confirming, or null
--}}
<div class="grid gap-6">
    <x-filament::section heading="Change" heading-tag="h4" :contained="false">
        <dl class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-[max-content_minmax(0,1fr)]">
            <dt class="text-gray-600 dark:text-gray-400">From</dt>
            <dd class="min-w-0 font-medium wrap-anywhere text-gray-950 dark:text-white">{{ $from }}</dd>
            <dt class="text-gray-600 dark:text-gray-400">To</dt>
            <dd class="min-w-0 font-medium wrap-anywhere text-gray-950 dark:text-white">{{ $to }}</dd>
            @foreach ($details as $label => $value)
                <dt class="text-gray-600 dark:text-gray-400">{{ $label }}</dt>
                <dd class="min-w-0 font-medium wrap-anywhere text-gray-950 dark:text-white">{{ $value }}</dd>
            @endforeach
            <dt class="text-gray-600 dark:text-gray-400">Reason</dt>
            <dd class="min-w-0 font-medium wrap-anywhere text-gray-950 dark:text-white">{{ $reason !== '' ? $reason : '—' }}</dd>
        </dl>
    </x-filament::section>

    @if ($warning)
        <x-filament::callout color="warning" :description="$warning" />
    @endif
</div>
