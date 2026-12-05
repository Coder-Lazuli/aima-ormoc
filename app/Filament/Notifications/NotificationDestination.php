<?php

namespace App\Filament\Notifications;

use App\Filament\Donor\Pages\AccountContacts;
use App\Filament\Donor\Pages\BloodDrives;
use App\Filament\Donor\Pages\Home;
use App\Filament\Donor\Resources\OpenRequests\OpenRequestResource;
use App\Filament\Facility\Pages\Tenancy\EditFacilityProfile;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodUnits\UnitPageLocator;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\BsfDecommissionedResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Models\BloodDrive;
use App\Models\NotificationAudience;
use Filament\Facades\Filament;
use Illuminate\Support\Str;

/**
 * R6.1 (drafted, B169): where a notification leads, on each of the three panels. A notification has a destination by its kind (the
 * label, cheap, shown on the card) and the link is worked out when it is clicked, with the viewer's own access then, so a request,
 * drive or unit that is no longer theirs gives no link rather than a page that says not found. Opening it marks it read.
 */
class NotificationDestination
{
    /** What the card says it leads to, or null for a kind that leads nowhere. */
    public function label(NotificationAudience $audience): ?string
    {
        return match ($this->typeCode($audience)) {
            'BLOOD_REQUEST_MATCH' => 'View request',
            'DONATION_ELIGIBLE' => 'View donor home',
            'DRIVE_REMINDER', 'DRIVE_CANCELLED', 'DRIVE_RESCHEDULED', 'DRIVE_CANCELLATION_REVERTED' => 'View blood drives',
            'DRIVE_PARTNER_INVITED', 'DRIVE_PARTNER_ACCEPTED', 'DRIVE_PARTNER_DECLINED', 'DRIVE_PARTNER_INVITATION_CANCELLED', 'DRIVE_PARTNER_WITHDRAWN' => 'View blood drive',
            'INCOMING_UNIT_RESERVED', 'INCOMING_UNIT_WITHDRAWN', 'INCOMING_UNIT_REJECTED' => $this->hasBatch($audience) ? 'View batch' : 'View unit',
            'FACILITY_KIND_CHANGED', 'FACILITY_SUSPENDED', 'FACILITY_REACTIVATED', 'FACILITY_DECOMMISSIONED', 'FACILITY_CONTACT_REVOKED' => $this->panel() === 'admin' ? 'View facility' : 'View facility profile',
            'FACILITY_DECOMMISSION_FINISHED', 'FACILITY_DECOMMISSION_STOPPED' => 'View facility',
            'UNMASK_REQUESTED' => 'View audit record',
            'DEVICE_TRUSTED', 'PASSWORD_CHANGED', 'PASSWORD_RESET_COMPLETED',
            'CONTACT_UNCLAIMED', 'CONTACT_ADDED', 'CONTACT_RELEASED',
            'DONOR_ACCOUNT_SUSPENDED', 'DONOR_ACCOUNT_REACTIVATED', 'PROFILE_BLOCKED', 'PROFILE_UNBLOCKED',
            'APP_ADMIN_ACCOUNT_SUSPENDED', 'APP_ADMIN_ACCOUNT_REACTIVATED',
            'BSF_STAFF_ACCOUNT_SUSPENDED', 'BSF_STAFF_ACCOUNT_REACTIVATED', 'BSF_STAFF_ROLE_CHANGED', 'BSF_STAFF_FACILITY_CHANGED' => 'View account',
            default => null,
        };
    }

    /**
     * Opens a notification for the person it was sent to: it is marked read, and the link it leads to is returned, null when the kind
     * leads nowhere or what it was about is no longer theirs to open. Only a receipt already limited to the person's own is passed in.
     */
    public function open(NotificationAudience $audience): ?string
    {
        $audience->markAsRead();

        return $this->label($audience) === null ? null : $this->url($audience);
    }

    /** The link, resolved now with the viewer's access. */
    public function url(NotificationAudience $audience): ?string
    {
        $payload = $audience->notification?->notification ?? [];

        return match ($this->typeCode($audience)) {
            'BLOOD_REQUEST_MATCH' => $this->donorRequest($payload['request_id'] ?? null),
            'DONATION_ELIGIBLE' => Home::getUrl(panel: 'donor'),
            'DRIVE_REMINDER', 'DRIVE_CANCELLED', 'DRIVE_RESCHEDULED', 'DRIVE_CANCELLATION_REVERTED' => BloodDrives::getUrl(panel: 'donor'),
            'DRIVE_PARTNER_INVITED', 'DRIVE_PARTNER_ACCEPTED', 'DRIVE_PARTNER_DECLINED', 'DRIVE_PARTNER_INVITATION_CANCELLED', 'DRIVE_PARTNER_WITHDRAWN' => $this->drive($payload['blood_drive_id'] ?? null),
            'INCOMING_UNIT_RESERVED', 'INCOMING_UNIT_WITHDRAWN', 'INCOMING_UNIT_REJECTED' => $this->batch($payload['blood_batch_id'] ?? null) ?? $this->unit($payload),
            'FACILITY_KIND_CHANGED', 'FACILITY_SUSPENDED', 'FACILITY_REACTIVATED', 'FACILITY_DECOMMISSIONED', 'FACILITY_CONTACT_REVOKED' => $this->panel() === 'admin'
                ? $this->adminFacility($payload['facility_id'] ?? null)
                : EditFacilityProfile::getUrl(),
            'FACILITY_DECOMMISSION_FINISHED', 'FACILITY_DECOMMISSION_STOPPED' => $this->adminFacility($payload['facility_id'] ?? null),
            'UNMASK_REQUESTED' => $this->audit($payload['audit_id'] ?? null),
            'CONTACT_UNCLAIMED', 'CONTACT_ADDED', 'CONTACT_RELEASED' => $this->panel() === 'donor' ? AccountContacts::getUrl(panel: 'donor') : $this->account(),
            'DEVICE_TRUSTED', 'PASSWORD_CHANGED', 'PASSWORD_RESET_COMPLETED',
            'DONOR_ACCOUNT_SUSPENDED', 'DONOR_ACCOUNT_REACTIVATED', 'PROFILE_BLOCKED', 'PROFILE_UNBLOCKED',
            'APP_ADMIN_ACCOUNT_SUSPENDED', 'APP_ADMIN_ACCOUNT_REACTIVATED',
            'BSF_STAFF_ACCOUNT_SUSPENDED', 'BSF_STAFF_ACCOUNT_REACTIVATED', 'BSF_STAFF_ROLE_CHANGED', 'BSF_STAFF_FACILITY_CHANGED' => $this->account(),
            default => null,
        };
    }

    private function hasBatch(NotificationAudience $audience): bool
    {
        return isset(($audience->notification?->notification ?? [])['blood_batch_id']);
    }

    /** The batch the notice names, on the side the facility is on: the inbound one it is the destination of, or its own outbound one. */
    private function batch(mixed $batchId): ?string
    {
        if (! is_scalar($batchId)) {
            return null;
        }

        $inbound = InboundBatchResource::getEloquentQuery()->whereKey($batchId)->first();

        if ($inbound !== null && InboundBatchResource::canView($inbound)) {
            return InboundBatchResource::getUrl('view', ['record' => $inbound]);
        }

        $outbound = OutboundBatchResource::getEloquentQuery()->whereKey($batchId)->first();

        return $outbound !== null && OutboundBatchResource::canView($outbound)
            ? OutboundBatchResource::getUrl('view', ['record' => $outbound])
            : null;
    }

    /** The viewer's own account page, on the panel they are in. */
    private function account(): ?string
    {
        return Filament::getProfileUrl();
    }

    /** An open request the donor may still view; resolved now, so access lost since the notice arrived leads nowhere. */
    private function donorRequest(mixed $reference): ?string
    {
        if (! is_string($reference) || ! Str::isUuid($reference) || ! OpenRequestResource::canViewAny()) {
            return null;
        }

        $request = OpenRequestResource::getEloquentQuery()->whereKey($reference)->first();

        return $request !== null && OpenRequestResource::canView($request)
            ? OpenRequestResource::getUrl('view', ['record' => $request->getKey()], panel: 'donor')
            : null;
    }

    private function drive(mixed $driveId): ?string
    {
        if (! is_scalar($driveId) || ! BloodDriveResource::canViewAny()) {
            return null;
        }

        $drive = BloodDriveResource::getEloquentQuery()->whereKey($driveId)->first();

        return $drive instanceof BloodDrive && BloodDriveResource::canView($drive)
            ? BloodDriveResource::getUrl('view', ['record' => $drive])
            : null;
    }

    /**
     * The page of the unit the notice names, when it names no batch the facility may open (the first one that is still the facility's to open, for a notice naming several), where the
     * facility holds it, is awaiting it or let it go (UnitPageLocator, R7.4).
     *
     * @param  array<string, mixed>  $payload
     */
    private function unit(array $payload): ?string
    {
        $facility = Filament::getTenant();
        $user = Filament::auth()->user();
        $ids = isset($payload['blood_unit_ids']) && is_array($payload['blood_unit_ids']) ? $payload['blood_unit_ids'] : [$payload['blood_unit_id'] ?? null];

        foreach ($ids as $id) {
            if (! is_string($id) || $id === '') {
                continue;
            }

            $page = app(UnitPageLocator::class)->find($id, $facility, $user);

            if ($page !== null) {
                return $page['url'];
            }
        }

        return null;
    }

    private function audit(mixed $auditId): ?string
    {
        if (! is_scalar($auditId) || ! AuditResource::canViewAny()) {
            return null;
        }

        $audit = AuditResource::getEloquentQuery()->whereKey($auditId)->first();

        return $audit !== null && AuditResource::canView($audit) ? AuditResource::getUrl('view', ['record' => $audit]) : null;
    }

    /** A facility's page for an app administrator: the decommissioned list's when it is decommissioned, the verified list's otherwise. */
    private function adminFacility(mixed $facilityId): ?string
    {
        if (! is_scalar($facilityId)) {
            return null;
        }

        if (BsfDecommissionedResource::canViewAny() && ($gone = BsfDecommissionedResource::getEloquentQuery()->where('bsf_id', $facilityId)->first()) !== null) {
            return BsfDecommissionedResource::getUrl('view', ['record' => $gone]);
        }

        if (BsfVerifiedResource::canViewAny() && ($facility = BsfVerifiedResource::getEloquentQuery()->where('bsf_id', $facilityId)->first()) !== null) {
            return BsfVerifiedResource::getUrl('view', ['record' => $facility]);
        }

        return null;
    }

    private function panel(): ?string
    {
        return Filament::getCurrentPanel()?->getId();
    }

    private function typeCode(NotificationAudience $audience): ?string
    {
        $notification = $audience->notification;

        if ($notification === null) {
            return null;
        }

        $type = $notification->relationLoaded('type')
            ? $notification->getRelation('type')
            : $notification->type()->first();

        return $type?->code;
    }
}
