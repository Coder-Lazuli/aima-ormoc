<?php

namespace App\Services\BloodUnits;

use App\Models\BloodUnit;
use App\Models\BloodUnitCustodySnapshot;
use Closure;

/**
 * A staff member looks a unit up by the number it carries (the Scan unit code on the Our Units list):
 * a serial number, or a DIN and product code. Only what this facility may see is searched: the units
 * it holds, and the units it held before and let go (the copy it kept at the handover). Whether a
 * unit exists anywhere else is never revealed.
 */
class OurUnitFinder
{
    public function __construct(private readonly ExternalUnitMatcher $matcher) {}

    /**
     * Whether this facility knows a unit with this DIN, held now or held before: the scan then asks for the product code, since
     * a DIN alone does not name one unit. Nothing is said of a DIN only another facility has.
     */
    public function dinKnown(int $facilityId, string $din): bool
    {
        $din = trim($din);

        if ($din === '') {
            return false;
        }

        return BloodUnit::query()->visibleTo($facilityId)->where('external_din', $din)->exists()
            || BloodUnitCustodySnapshot::query()
                ->where('bsf_verified_id', $facilityId)
                ->whereIn('blood_id', BloodUnit::query()->where('external_din', $din)->select('serial_number'))
                ->exists();
    }

    /**
     * @param  Closure(BloodUnit): bool  $mayOpen  whether the signed-in staff member may open the unit's own page
     * @return BloodUnit|BloodUnitCustodySnapshot|null the unit to open, or what the facility kept of one it let go
     */
    public function find(int $facilityId, ?string $serial, ?string $din, ?string $productCode, Closure $mayOpen): BloodUnit|BloodUnitCustodySnapshot|null
    {
        $serial = filled($serial) ? trim((string) $serial) : null;
        $din = filled($din) ? trim((string) $din) : null;
        $productCode = filled($productCode) ? trim((string) $productCode) : null;

        if ($serial === null && ($din === null || $productCode === null)) {
            return null;
        }

        // Held now.
        $held = BloodUnit::query()
            ->visibleTo($facilityId)
            ->where(fn ($query) => $serial !== null
                ? $query->where('serial_number', $serial)->orWhere('external_serial_number', $serial)
                : $query->where('external_din', $din)->where('external_product_code', $productCode))
            ->first();

        if ($held !== null && $mayOpen($held)) {
            return $held;
        }

        // Held before: the unit is found by its number, and shown only when this facility kept a copy of it.
        $known = $held ?? ($serial !== null ? $this->matcher->bySerial($serial) : $this->matcher->byLabel($din, $productCode));

        return $known === null
            ? null
            : BloodUnitCustodySnapshot::query()
                ->where('bsf_verified_id', $facilityId)
                ->where('blood_id', $known->getKey())
                ->latest('id')
                ->first();
    }
}
