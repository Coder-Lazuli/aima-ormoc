<?php

namespace App\Services\Facilities;

use App\Models\BsfUnverified;
use Illuminate\Support\Facades\DB;

/**
 * R3.2 — who else's records refer to an unverified facility.
 *
 * A placeholder's name may be corrected by the staff who registered it only
 * while nothing outside their own facility mentions it: a rename changes what
 * another facility sees in its own records, which is a dispute rather than a
 * typo. "Another facility's record" is any row that refers to the placeholder
 * and belongs to a verified facility other than the registering one:
 *
 *  - a unit that names it as source or destination and is held by another
 *    facility, or whose custody or timeline ever passed through one;
 *  - a blood request made on behalf of it by another facility;
 *  - a donation attempt recorded by another facility that names it as the
 *    intended facility.
 *
 * A placeholder registered before its registering facility was recorded has no
 * owner to compare with, so every reference counts as another facility's.
 */
class UnverifiedFacilityReferences
{
    public function referencedByOtherFacilities(BsfUnverified $unverified): bool
    {
        $owner = $unverified->created_by_bsf_verified_id;
        $facilityId = $unverified->bsf_id;

        $other = fn (string $column) => fn ($query) => $owner === null
            ? $query->whereNotNull($column)
            : $query->where($column, '!=', $owner);

        // The batches that are for it: a unit in one is set aside for it (R4.2.10).
        $batchesFor = fn ($query) => $query->select('id')->from('blood_batches')->where('destination_bsf_id', $facilityId);

        // Units that name it, held by another facility.
        $heldElsewhere = DB::table('blood_units')
            ->where(fn ($query) => $query->where('source_bsf_id', $facilityId)->orWhereIn('batch_id', $batchesFor))
            ->where($other('kept_by_verified_bsf'))
            ->exists();

        if ($heldElsewhere) {
            return true;
        }

        // Units that name it whose history passed through another facility.
        $passedThrough = DB::table('blood_unit_timeline as t')
            ->join('blood_units as u', 'u.serial_number', '=', 't.blood_id')
            ->where(fn ($query) => $query->where('u.source_bsf_id', $facilityId)->orWhereIn('u.batch_id', $batchesFor))
            ->where($other('t.bsf_verified_id_at_time'))
            ->exists();

        if ($passedThrough) {
            return true;
        }

        $requested = DB::table('blood_requests')
            ->where('from_unverified_bsf_id', $unverified->getKey())
            ->where($other('from_verified_bsf_id'))
            ->exists();

        if ($requested) {
            return true;
        }

        return DB::table('donation_attempts')
            ->where('walkin_intended_bsf_id', $facilityId)
            ->where($other('blood_bank_id'))
            ->exists();
    }
}
