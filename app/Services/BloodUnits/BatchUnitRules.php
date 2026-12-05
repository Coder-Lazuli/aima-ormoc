<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodServiceFacility;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\Donations\DonationTargetService;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.2.10, R4.2.7: who and what may go into a batch for a facility's stock. One definition, used by the scan's quick
 * check and again by the submit, so the two cannot disagree (a unit another staff member took in between is caught at the
 * submit with the same words).
 *
 * A unit may join when this facility holds it, it is stored or still in screening, it has not expired and it is reserved
 * for nothing and in no batch. A unit still processing may not: its components do not exist yet.
 */
class BatchUnitRules
{
    public function __construct(
        private readonly DonationTargetService $targets,
        private readonly BloodUnitCustody $custody,
    ) {}

    /**
     * The unit a scan names, among the units this facility holds: by serial number (the system's own or one the unit
     * arrived with), or by the DIN and product code of its label. A number that is not a unit of this facility is simply
     * not found, as in Scan unit code, so another facility's unit is never revealed.
     */
    public function find(int $facilityId, ?string $serial, ?string $din, ?string $productCode): ?BloodUnit
    {
        $serial = filled($serial) ? trim((string) $serial) : null;
        $din = filled($din) ? trim((string) $din) : null;
        $productCode = filled($productCode) ? trim((string) $productCode) : null;

        if ($serial === null && ($din === null || $productCode === null)) {
            return null;
        }

        return BloodUnit::query()
            ->where('kept_by_verified_bsf', $facilityId)
            ->where(fn (Builder $query) => $serial !== null
                ? $query->where('serial_number', $serial)->orWhere('external_serial_number', $serial)
                : $query->where('external_din', $din)->where('external_product_code', $productCode))
            ->first();
    }

    /**
     * Whether a number is the DIN of a unit this facility holds: the scan then asks for the product code, since a DIN is shared by
     * the components of one donation.
     */
    public function dinKnown(int $facilityId, string $code): bool
    {
        $code = trim($code);

        return $code !== '' && BloodUnit::query()->where('kept_by_verified_bsf', $facilityId)->where('external_din', $code)->exists();
    }

    /**
     * Why the unit cannot go into a batch, in words for the staff member, or null when it can. Authorization is a
     * separate question (the custody gate); this is what the unit itself allows.
     */
    public function unitRefusal(BloodUnit $unit, ?BloodBatch $into = null): ?string
    {
        if ($unit->batch_id !== null) {
            return $into !== null && (string) $unit->batch_id === (string) $into->getKey()
                ? 'Already in this batch.'
                : 'Already in batch '.$unit->batch?->reference().'.';
        }

        if ($unit->request_unit_id !== null) {
            return 'Already reserved for a blood request.';
        }

        if ($unit->status === BloodUnitStatus::Processing) {
            return 'Still being processed: its components are not made yet.';
        }

        if (! in_array($unit->status, [BloodUnitStatus::Stored, BloodUnitStatus::Quarantined], true)) {
            return 'A unit that is '.strtolower($unit->status->getLabel()).' cannot be set aside.';
        }

        if ($unit->expiration !== null && $unit->expiration->lte(now())) {
            return 'Past its expiration.';
        }

        return null;
    }

    /**
     * Why a facility cannot be the target of a batch, or null when it can: it must be one a unit can be set aside for as
     * stock (an active verified facility, or an unverified one not verified since; R3.1), and not the sender itself.
     */
    public function destinationRefusal(int $destinationBsfId, BsfStaffAccount $actor): ?string
    {
        $actor->loadMissing('bsfVerified');

        if ((int) $destinationBsfId === (int) $actor->bsfVerified?->bsf_id) {
            return 'Choose another facility: these units are already held here.';
        }

        $facility = $this->targets->destinationFacilities()->whereKey($destinationBsfId)->first();

        return $facility instanceof BloodServiceFacility ? null : 'That facility is not available.';
    }

    /** Whether the account may act on the unit at all: active staff of the facility that holds it. */
    public function mayActOn(BloodUnit $unit, BsfStaffAccount $actor): bool
    {
        return $this->custody->holds($unit, $actor);
    }
}
