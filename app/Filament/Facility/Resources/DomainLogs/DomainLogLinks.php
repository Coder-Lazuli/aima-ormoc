<?php

namespace App\Filament\Facility\Resources\DomainLogs;

use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DonationAttempts\DonationAttemptResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Models\DomainLog;
use App\Support\DomainLogSource;

/**
 * B62: where a Domain Log entry's subject opens. A unit opens its page (a unit the facility has since handed on lands on
 * the record it kept, see UnitPageLocator), a donation attempt and a drive their pages, and a slot, like a request's own
 * event, the request. The page it opens still applies its own rules: an attempt of a blocked donor is refused to plain
 * staff (R2.2), as it is from any other link.
 */
class DomainLogLinks
{
    public static function subject(DomainLog $entry): ?string
    {
        $ref = $entry->subject_ref;

        if ($ref === null || $ref === '') {
            return null;
        }

        return match ($entry->getSourceEnum()) {
            DomainLogSource::BloodUnit => BloodUnitResource::getUrl('view', ['record' => $ref]),
            DomainLogSource::DonationAttempt => DonationAttemptResource::getUrl('view', ['record' => $ref]),
            DomainLogSource::RequestUnit => $entry->request_ref === null ? null : BloodRequestResource::getUrl('view', ['record' => $entry->request_ref]),
            DomainLogSource::BloodDrive => BloodDriveResource::getUrl('view', ['record' => $ref]),
            // The sender's own batch, which is the only one its log holds.
            DomainLogSource::BloodBatch => OutboundBatchResource::getUrl('view', ['record' => $ref]),
            default => null,
        };
    }
}
