{{--
    R4.2.11 (drafted): a blood unit's progression. Presentational only: every value comes from UnitProgressionEntry, drawn by the
    shared progression component.
--}}
@php
    $progression = $entry->progression();
@endphp

<div class="fi-in-entry-content">
    <x-progression :steps="$progression->steps" :outcome="$progression->outcome" label="Blood unit progression" />
</div>
