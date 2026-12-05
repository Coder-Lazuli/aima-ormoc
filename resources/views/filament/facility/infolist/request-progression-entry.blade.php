{{--
    R5.1 (drafted): a blood request's progression. Presentational only: every value comes from RequestProgressionEntry, drawn by
    the shared progression component.
--}}
@php
    $progression = $entry->progression();
@endphp

<div class="fi-in-entry-content">
    <x-progression :steps="$progression->steps" :outcome="$progression->outcome" label="Blood request progression" />
</div>
