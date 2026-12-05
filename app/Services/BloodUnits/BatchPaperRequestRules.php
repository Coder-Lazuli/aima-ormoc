<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Models\BloodUnit;
use App\Models\BsfUnverified;
use Illuminate\Support\Collection;

/**
 * R4.2.10, R5.2: what a batch for an unverified facility's paper request may hold. One definition, used by the scan's quick
 * check and again by the submit, as BatchUnitRules is for a facility's stock.
 *
 * The facility names the blood type the paper asks for (the type and Rh, as "O+"), and the batch holds as many units of it as
 * the facility has, of any component. Each unit must already be stored: the request is made and filled in one submit, so
 * there is no slot to wait on a screening result.
 */
class BatchPaperRequestRules
{
    public function __construct(private readonly BatchUnitRules $units) {}

    /** Why a facility cannot be the one a paper request is for, or null when it can: it must be an unverified one. */
    public function facilityRefusal(int $bsfId): ?string
    {
        return BsfUnverified::query()->where('bsf_id', $bsfId)->notPromoted()->exists()
            ? null
            : 'Choose the unverified facility whose request this is.';
    }

    /** The blood type and Rh factor of a group as staff read it ("O+"), or null when it is none of the eight. */
    public static function split(string $group): ?array
    {
        if (! array_key_exists($group, DonationStageForms::BLOOD_GROUPS)) {
            return null;
        }

        return [substr($group, 0, -1), str_ends_with($group, '+') ? 'POSITIVE' : 'NEGATIVE'];
    }

    /** Why the unit cannot go in a paper request for this blood type, or null when it can. */
    public function unitRefusal(BloodUnit $unit, string $group): ?string
    {
        if (($reason = $this->units->unitRefusal($unit)) !== null) {
            return $reason;
        }

        if ($unit->status !== BloodUnitStatus::Stored) {
            return 'Still in screening: a paper request takes stored units only.';
        }

        if (self::group($unit) !== $group) {
            return 'Not the blood type the request asks for ('.$group.').';
        }

        return null;
    }

    /**
     * Every unit's refusal for the submit. Empty when the whole set can go in one request.
     *
     * @param  Collection<int, BloodUnit>  $units
     * @return array<string, string> serial number => reason
     */
    public function refusals(Collection $units, string $group): array
    {
        $refused = [];

        foreach ($units as $unit) {
            $reason = $this->unitRefusal($unit, $group);

            if ($reason !== null) {
                $refused[(string) $unit->getKey()] = $reason;
            }
        }

        return $refused;
    }

    /** The unit's blood type as staff read it: O+, AB-. */
    public static function group(BloodUnit $unit): string
    {
        return $unit->type.($unit->rh_factor === 'POSITIVE' ? '+' : '-');
    }
}
