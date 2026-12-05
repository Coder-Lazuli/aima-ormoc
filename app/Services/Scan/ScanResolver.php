<?php

namespace App\Services\Scan;

use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\Donors\Pages\ViewDonor;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\Facility\Resources\TransferredUnits\TransferredUnitResource;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodUnits\OurUnitFinder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * R8.1 (B160, drafted): the one scan. A code a scanner or a keyboard enters is a donor's account code, a blood request, a batch
 * or a blood unit's serial number (all UUIDs, each in a table of its own), or the number a unit arrived with: an outside serial
 * number, or a DIN that needs its product code to name one unit.
 *
 * A UUID is looked for as a donor, a request, a batch and a unit first, and as an outside serial number or a DIN last. Anything
 * else cannot be one of those, so it goes straight to the units. Each code opens the record's own page, where its actions are;
 * a donor opens their attempt in progress at this facility, otherwise their page.
 *
 * Only what the facility may see is found (R7.4), and a code it may not see is simply not found, whatever the reason.
 */
class ScanResolver
{
    public function __construct(
        private readonly OurUnitFinder $units,
        private readonly BloodRequestVisibility $visibility,
    ) {}

    public function resolve(string $code, ?string $productCode, BsfStaffAccount $staff): ScanResult
    {
        $code = trim($code);
        $productCode = filled($productCode) ? trim((string) $productCode) : null;

        if ($code === '') {
            return ScanResult::notFound();
        }

        if (Str::isUuid($code)) {
            $found = $this->donor($code, $staff) ?? $this->request($code, $staff) ?? $this->batch($code, $staff) ?? $this->unit($code, null, null, $staff);

            if ($found !== null) {
                return $found;
            }
        } elseif (($found = $this->unit($code, null, null, $staff)) !== null) {
            // Not a UUID, so not one of the system's own codes: an outside serial number.
            return $found;
        }

        // Last: a DIN. Its product code names the unit, so it is asked for when it was not given.
        if ($productCode === null) {
            return $this->units->dinKnown((int) $staff->bsf_verified_id, $code) ? ScanResult::needsProductCode() : ScanResult::notFound();
        }

        return $this->unit(null, $code, $productCode, $staff) ?? ScanResult::notFound();
    }

    /** A donor's code: their attempt in progress at this facility, otherwise their page. A blocked donor finds nobody. */
    private function donor(string $code, BsfStaffAccount $staff): ?ScanResult
    {
        $donor = Donor::findByAccountCode($code);

        if ($donor === null) {
            return null;
        }

        $attempt = DonationAttempt::query()
            ->where('donor_id', $donor->getKey())
            ->whereIn('status', DonationAttemptStatus::openValues())
            ->where('blood_bank_id', $staff->bsf_verified_id)
            ->first();

        return ScanResult::found('donor', $attempt !== null
            ? DonationAttemptResource::getUrl('view', ['record' => $attempt])
            : ViewDonor::getUrl(['record' => $donor]));
    }

    private function request(string $code, BsfStaffAccount $staff): ?ScanResult
    {
        $request = BloodRequest::query()->find($code);

        return $request !== null && $this->visibility->mayView($request, $staff)
            ? ScanResult::found('request', ViewBloodRequest::getUrl(['record' => $request]))
            : null;
    }

    /** A batch this facility sends or receives: the sender's page for the sender, the receiver's for the receiver. */
    private function batch(string $code, BsfStaffAccount $staff): ?ScanResult
    {
        $staff->loadMissing('bsfVerified');

        $batch = BloodBatch::query()
            ->where(fn (Builder $query): Builder => $query
                ->from((int) $staff->bsf_verified_id)
                ->orWhere(fn (Builder $received): Builder => $received->to((int) $staff->bsfVerified?->bsf_id)))
            ->find($code);

        if ($batch === null) {
            return null;
        }

        return ScanResult::found('batch', (int) $batch->from_verified_bsf_id === (int) $staff->bsf_verified_id
            ? OutboundBatchResource::getUrl('view', ['record' => $batch])
            : InboundBatchResource::getUrl('view', ['record' => $batch]));
    }

    /** A unit by its serial number (the system's own or an outside one), or by a DIN with its product code. */
    private function unit(?string $serial, ?string $din, ?string $productCode, BsfStaffAccount $staff): ?ScanResult
    {
        $found = $this->units->find(
            (int) $staff->bsf_verified_id,
            $serial,
            $din,
            $productCode,
            fn (BloodUnit $unit): bool => $staff->user?->can('view', $unit) ?? false,
        );

        if ($found === null) {
            return null;
        }

        return ScanResult::found('unit', $found instanceof BloodUnit
            ? BloodUnitResource::getUrl('view', ['record' => $found])
            : TransferredUnitResource::getUrl('view', ['record' => $found]));
    }
}
