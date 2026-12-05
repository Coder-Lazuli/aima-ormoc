{{--
    R4.2.12 (drafted): a batch's progression. Presentational only: every value comes from BatchProgressionEntry, drawn by the
    shared progression component.
--}}
@php
    $progression = $entry->progression();
@endphp

<div class="fi-in-entry-content">
    <x-progression :steps="$progression->steps" :outcome="$progression->outcome" label="Batch progression" />
</div>
