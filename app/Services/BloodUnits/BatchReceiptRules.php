<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.2.10, R7.4: how the receiving facility finds, by scanning, a unit of a batch a courier has brought. The unit is still
 * the sender's, so only the units of this one batch can be named: a number of any other unit, the facility's own or another
 * batch's, is simply not in the batch, and nothing about it is said.
 */
class BatchReceiptRules
{
    /** The unit a scan names among this batch's units: by serial number (the system's own or one it arrived with), or DIN and product code. */
    public function find(BloodBatch $batch, ?string $serial, ?string $din, ?string $productCode): ?BloodUnit
    {
        $serial = filled($serial) ? trim((string) $serial) : null;
        $din = filled($din) ? trim((string) $din) : null;
        $productCode = filled($productCode) ? trim((string) $productCode) : null;

        if ($serial === null && ($din === null || $productCode === null)) {
            return null;
        }

        return $batch->units()
            ->where(fn (Builder $query) => $serial !== null
                ? $query->where('serial_number', $serial)->orWhere('external_serial_number', $serial)
                : $query->where('external_din', $din)->where('external_product_code', $productCode))
            ->first();
    }

    /** Whether a number is the DIN of a unit of this batch: the scan then asks for the product code. */
    public function dinKnown(BloodBatch $batch, string $code): bool
    {
        $code = trim($code);

        return $code !== '' && $batch->units()->where('external_din', $code)->exists();
    }

    /** Why a unit of the batch cannot be received now, or null when it can: only a unit a courier has is taken in. */
    public function refusal(BloodUnit $unit): ?string
    {
        return $unit->status === BloodUnitStatus::InTransit
            ? null
            : 'This unit is not with the courier yet.';
    }
}
