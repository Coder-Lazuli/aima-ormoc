<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;

/**
 * R4.2.9 — before an external unit is added, find out whether the system has
 * already seen it. A unit that left the system (TRANSFERRED_OUT_OF_SYS) and
 * comes back is a re-entry, not a new unit, and its record is reused; a unit
 * that is still in the system cannot be added a second time by anyone.
 *
 * Two ways to name a unit: the serial number the system gave it, or the DIN and
 * product code printed on its ISBT 128 label. The pair is what identifies a
 * unit by label, since components of one donation share the DIN.
 */
class ExternalUnitMatcher
{
    /**
     * By serial number. The system's own serial number has priority; a plain
     * serial number a unit arrived with is the fallback.
     */
    public function bySerial(string $serial): ?BloodUnit
    {
        $serial = trim($serial);

        if ($serial === '') {
            return null;
        }

        return BloodUnit::query()->find($serial)
            ?? BloodUnit::query()->where('external_serial_number', $serial)->first();
    }

    /** Whether a value is a DIN already on record, so it was entered under the wrong choice. */
    public function isKnownDin(string $value): bool
    {
        $value = trim($value);

        return $value !== '' && BloodUnit::query()->where('external_din', $value)->exists();
    }

    /**
     * Whether a value is already a serial number on record (the system's own or one a unit arrived with), so as a DIN it would be
     * read two ways by the scan (R8.1).
     */
    public function isKnownSerial(string $value): bool
    {
        $value = trim($value);

        return $value !== '' && BloodUnit::query()->where(fn ($units) => $units->where('serial_number', $value)->orWhere('external_serial_number', $value))->exists();
    }

    public function byLabel(string $din, string $productCode): ?BloodUnit
    {
        $din = trim($din);
        $productCode = trim($productCode);

        if ($din === '' || $productCode === '') {
            return null;
        }

        return BloodUnit::query()
            ->where('external_din', $din)
            ->where('external_product_code', $productCode)
            ->first();
    }

    /** Whether a matched unit may come back through this pathway. */
    public function canReenter(BloodUnit $unit): bool
    {
        return $unit->status === BloodUnitStatus::TransferredOutOfSystem;
    }
}
