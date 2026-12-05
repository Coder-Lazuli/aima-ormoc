<div class="flex flex-col gap-2">
    @foreach ($rows as $row)
        <x-donor.request-row :blood="$row['blood']" :needed="$row['needed']" :progress="$row['progress']" :url="$row['url']" :requester="$row['requester']" :emergency="$row['emergency']" />
    @endforeach
</div>

@if ($paginator->hasPages())
    <div class="mt-4">
        @include('filament.donor.partials.pagination', ['paginator' => $paginator])
    </div>
@endif
