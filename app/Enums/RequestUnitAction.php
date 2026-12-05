<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum RequestUnitAction: string implements HasColor, HasIcon, HasLabel
{
    case RequestMade = 'REQUEST_MADE';
    case ScreeningUnit = 'SCREENING_UNIT';
    case MarkedReadyForPickup = 'MARKED_READY_FOR_PICKUP';
    case SentForTransit = 'SENT_FOR_TRANSIT';
    case MarkedOnSite = 'MARKED_ON_SITE';
    case Issued = 'ISSUED';
    case SenderCancelled = 'SENDER_CANCELLED';
    case RequesterCancelled = 'REQUESTER_CANCELLED';
    case DonorFailed = 'DONOR_FAILED';
    case UnitRejected = 'UNIT_REJECTED';
    case RequesterDeclined = 'REQUESTER_DECLINED';
    // B68: events of the request itself, with no slot. They never move a slot's status.
    case Published = 'PUBLISHED';
    case EmergencyMarked = 'EMERGENCY_MARKED';
    case EmergencyCleared = 'EMERGENCY_CLEARED';
    case PatientCorrected = 'PATIENT_CORRECTED';
    case BloodTypeChanged = 'BLOOD_TYPE_CHANGED';

    public function getLabel(): string
    {
        return match ($this) {
            self::RequestMade => 'Request made',
            self::ScreeningUnit => 'Unit linked for screening',
            self::MarkedReadyForPickup => 'Marked ready for pickup',
            self::SentForTransit => 'Sent for transit',
            self::MarkedOnSite => 'Marked on site',
            self::Issued => 'Issued',
            self::SenderCancelled => 'Sender cancelled',
            self::RequesterCancelled => 'Requester cancelled',
            self::DonorFailed => 'Donor failed',
            self::UnitRejected => 'Unit rejected',
            self::RequesterDeclined => 'Requester declined',
            self::Published => 'Published',
            self::EmergencyMarked => 'Marked as emergency',
            self::EmergencyCleared => 'Emergency cleared',
            self::PatientCorrected => 'Patient details corrected',
            self::BloodTypeChanged => 'Blood type changed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::RequestMade, self::MarkedOnSite, self::Issued, self::Published => 'primary',
            self::EmergencyMarked => 'warning',
            self::EmergencyCleared, self::PatientCorrected, self::BloodTypeChanged => 'gray',
            self::ScreeningUnit, self::MarkedReadyForPickup, self::SentForTransit => 'info',
            self::SenderCancelled, self::RequesterCancelled, self::DonorFailed, self::UnitRejected, self::RequesterDeclined => 'danger',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::RequestMade => Heroicon::OutlinedClipboardDocument,
            self::ScreeningUnit => Heroicon::OutlinedBeaker,
            self::MarkedReadyForPickup => Heroicon::OutlinedArchiveBox,
            self::SentForTransit => Heroicon::OutlinedTruck,
            self::MarkedOnSite, self::Issued => Heroicon::OutlinedCheckCircle,
            self::SenderCancelled, self::RequesterCancelled, self::DonorFailed, self::UnitRejected, self::RequesterDeclined => Heroicon::OutlinedNoSymbol,
            self::Published => Heroicon::OutlinedMegaphone,
            self::EmergencyMarked, self::EmergencyCleared => Heroicon::OutlinedExclamationTriangle,
            self::PatientCorrected, self::BloodTypeChanged => Heroicon::OutlinedPencilSquare,
        };
    }

    /** B68: an event of the request itself, recorded with no slot and never read as a slot's status. */
    public function isRequestLevel(): bool
    {
        return in_array($this, [self::Published, self::EmergencyMarked, self::EmergencyCleared, self::PatientCorrected, self::BloodTypeChanged], true);
    }

    /**
     * R5.2: the actions that close a slot because it is no longer needed. These
     * are the only actions a staff member records as a direct decision rather
     * than as the consequence of something that happened to a unit.
     *
     * REQUESTER_DECLINED is deliberately absent. It is a direct decision too,
     * but it reopens the slot rather than closing it - the requester declined
     * one unit, not the need - so it derives PENDING and belongs with
     * UNIT_REJECTED, not here. v13 keeps the two distinct for the same reason.
     */
    public function isCancellation(): bool
    {
        return in_array($this, [self::SenderCancelled, self::RequesterCancelled, self::DonorFailed], true);
    }
}
