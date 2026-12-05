<?php

namespace Tests\Support;

use App\Models\BsfVerified;
use App\Models\FacilityPersonnel;

/** What a UAT session leaves under a facility's Other Personnel: each listed person and how many records name them. */
final class UatPersonnelRecords
{
    /** @return array<string, int> the records (steps and requests) naming each person of the facility, by name */
    public static function counts(BsfVerified $facility): array
    {
        return FacilityPersonnel::query()
            ->forFacility($facility->getKey())
            ->withRecordCount()
            ->pluck('records_count', 'name')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }
}
