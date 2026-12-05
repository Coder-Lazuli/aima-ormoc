<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;
use LogicException;

enum RequestUnitStatus: string implements HasColor, HasIcon, HasLabel
{
    case Pending = 'PENDING';
    case ScreeningUnit = 'SCREENING_UNIT';
    case ReadyForPickup = 'READY_FOR_PICKUP';
    case TransferredOutOfSys = 'TRANSFERRED_OUT_OF_SYS';
    case InTransit = 'IN_TRANSIT';
    case OnSite = 'ON_SITE';
    case Issued = 'ISSUED';
    case Cancelled = 'CANCELLED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::ScreeningUnit => 'Screening unit',
            self::ReadyForPickup => 'Ready for pickup',
            self::TransferredOutOfSys => 'Transferred out of the system',
            self::InTransit => 'In transit',
            self::OnSite => 'On site',
            self::Issued => 'Issued',
            self::Cancelled => 'Cancelled',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::ScreeningUnit, self::ReadyForPickup, self::InTransit => 'info',
            self::TransferredOutOfSys, self::OnSite, self::Issued => 'success',
            self::Cancelled => 'danger',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Pending => Heroicon::OutlinedClock,
            self::ScreeningUnit => Heroicon::OutlinedBeaker,
            self::ReadyForPickup => Heroicon::OutlinedArchiveBox,
            self::TransferredOutOfSys => Heroicon::OutlinedArrowRightCircle,
            self::InTransit => Heroicon::OutlinedTruck,
            self::OnSite, self::Issued => Heroicon::OutlinedCheckCircle,
            self::Cancelled => Heroicon::OutlinedNoSymbol,
        };
    }

    /**
     * R5.2: a slot is only "open" for a new match while PENDING. From the
     * moment a unit is linked it moves to SCREENING_UNIT and the slot can no
     * longer accept a competing unit.
     */
    public function isOpenForMatch(): bool
    {
        return $this === self::Pending;
    }

    /**
     * R5.1/R5.2: whether a slot can still be cancelled. One already issued, in transit or out of the system is past
     * the point of release, and a cancelled one has nothing left to cancel.
     */
    public function canBeCancelled(): bool
    {
        return ! in_array($this, [self::Cancelled, self::Issued, self::InTransit, self::TransferredOutOfSys], true);
    }

    /**
     * R5.2: the single status derivation for a progress event. Staff never pick
     * a slot status directly - they record the underlying event, and the status
     * follows from it.
     *
     * SENT_FOR_TRANSIT resolves to IN_TRANSIT here; R5.2's unverified-facility
     * mode deliberately diverges to TRANSFERRED_OUT_OF_SYS for that same
     * action, and passes the divergent status explicitly as an override rather
     * than duplicating this mapping.
     *
     * REQUESTER_DECLINED resolves to PENDING, not CANCELLED. v13 keeps it
     * distinct from UNIT_REJECTED precisely because the unit is fine and only
     * unwanted here, so the slot reopens for another unit - and it reopens
     * rather than closing the request, since the patient still needs it. It
     * used to sit in the cancellation group with SENDER_CANCELLED and friends,
     * which would have closed the request over a unit the requester declined.
     */
    public static function forAction(RequestUnitAction $action): self
    {
        return match ($action) {
            RequestUnitAction::RequestMade,
            RequestUnitAction::UnitRejected,
            RequestUnitAction::RequesterDeclined => self::Pending,
            RequestUnitAction::ScreeningUnit => self::ScreeningUnit,
            RequestUnitAction::MarkedReadyForPickup => self::ReadyForPickup,
            RequestUnitAction::SentForTransit => self::InTransit,
            RequestUnitAction::MarkedOnSite => self::OnSite,
            RequestUnitAction::Issued => self::Issued,
            RequestUnitAction::SenderCancelled,
            RequestUnitAction::RequesterCancelled,
            RequestUnitAction::DonorFailed => self::Cancelled,
            // B68: events of the request, never of a slot.
            RequestUnitAction::Published,
            RequestUnitAction::EmergencyMarked,
            RequestUnitAction::EmergencyCleared,
            RequestUnitAction::PatientCorrected,
            RequestUnitAction::BloodTypeChanged => throw new LogicException('A request-level action does not move a slot.'),
        };
    }

    /**
     * R5.1: whether a slot counts as arrived for the request-level
     * UNITS_ON_SITE aggregate.
     */
    public function isOnSiteOrLater(): bool
    {
        return in_array($this, [
            self::OnSite,
            self::Issued,
            self::TransferredOutOfSys,
        ], true);
    }
}
