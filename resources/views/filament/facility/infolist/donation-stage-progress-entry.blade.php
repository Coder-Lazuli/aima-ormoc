{{--
    R4.1 donation-attempt stage progression. Presentational only: every value comes from DonationStageProgressEntry, drawn by the
    shared progression component.
--}}
<div class="fi-in-entry-content">
    <x-progression :steps="$entry->steps()" :outcome="$entry->outcome()" label="Donation progression" />
</div>
