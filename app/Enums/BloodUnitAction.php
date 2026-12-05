<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/**
 * R4.2's consolidated action/status reference table, as a value set.
 *
 * Every case here must exist as a value of `blood_unit_timeline.action`, which
 * the schema enforces on both drivers (MySQL as an ENUM, SQLite as a CHECK).
 * The inverse is not required: v13:614 deliberately leaves the lapse's action
 * cell unnamed, so ISSUED_UNRETURNED is a *status* written straight to
 * `blood_units` with no timeline row behind it. See
 * tests/Unit/BloodUnitLifecycleTableTest.php, which pins both directions.
 */
enum BloodUnitAction: string implements HasColor, HasIcon, HasLabel
{
    /**
     * R4.2.9: a unit that entered inventory from outside this system - an
     * unverified facility, or a facility predating our own tracking of it.
     * There is no donation behind it, so this is its first and only entry.
     */
    case Added = 'ADDED';

    case Collected = 'COLLECTED';
    case ProcessedToComponent = 'PROCESSED_TO_COMPONENT';
    case ProcessedFromWholeBlood = 'PROCESSED_FROM_WHOLE_BLOOD';
    case PassedScreening = 'PASSED_SCREENING';
    case FailedScreening = 'FAILED_SCREENING';
    case Aliquoted = 'ALIQUOTED';
    case AliquotedFromParent = 'ALIQUOTED_FROM_PARENT';
    case Stored = 'STORED';
    case PassedCrossmatching = 'PASSED_CROSSMATCHING';
    case FailedCrossmatching = 'FAILED_CROSSMATCHING';
    case Issued = 'ISSUED';
    case ReturnedUnopened = 'RETURNED_UNOPENED';
    case Reserved = 'RESERVED';
    case ReservationCleared = 'RESERVATION_CLEARED';
    case Expired = 'EXPIRED';
    case Discarded = 'DISCARDED';
    case Transferred = 'TRANSFERRED';
    /** R4.2.10: the unit went from one batch to another in one step, whatever the new target. */
    case Moved = 'MOVED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Added => 'Added',
            self::Collected => 'Collected',
            self::ProcessedToComponent => 'Processed to component',
            self::ProcessedFromWholeBlood => 'Processed from whole blood',
            self::PassedScreening => 'Passed screening',
            self::FailedScreening => 'Failed screening',
            self::Aliquoted => 'Aliquoted',
            self::AliquotedFromParent => 'Aliquoted from parent',
            self::Stored => 'Stored',
            self::PassedCrossmatching => 'Passed crossmatching',
            self::FailedCrossmatching => 'Failed crossmatching',
            self::Issued => 'Issued',
            self::ReturnedUnopened => 'Returned unopened',
            self::Reserved => 'Reserved',
            self::ReservationCleared => 'Reservation cleared',
            self::Expired => 'Expired',
            self::Discarded => 'Discarded',
            self::Transferred => 'Transferred',
            self::Moved => 'Moved to another batch',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Collected => 'primary',
            // Administrative intake from outside the system - deliberately
            // neutral: no clinical step is being claimed by this row.
            self::Added => 'gray',
            self::ProcessedToComponent, self::ProcessedFromWholeBlood, self::Aliquoted, self::AliquotedFromParent => 'info',
            self::PassedScreening, self::Stored, self::PassedCrossmatching => 'success',
            self::FailedScreening, self::FailedCrossmatching, self::Expired, self::Discarded => 'danger',
            self::Issued, self::Transferred => 'primary',
            self::ReturnedUnopened, self::ReservationCleared => 'warning',
            self::Reserved, self::Moved => 'info',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Collected => Heroicon::OutlinedPlus,
            self::Added => Heroicon::OutlinedInbox,
            self::ProcessedToComponent, self::ProcessedFromWholeBlood => Heroicon::OutlinedClipboardDocumentList,
            self::PassedScreening => Heroicon::OutlinedCheckBadge,
            self::FailedScreening => Heroicon::OutlinedNoSymbol,
            self::Aliquoted, self::AliquotedFromParent => Heroicon::OutlinedArrowPath,
            self::Stored => Heroicon::OutlinedArchiveBox,
            self::PassedCrossmatching => Heroicon::OutlinedBeaker,
            self::FailedCrossmatching => Heroicon::OutlinedNoSymbol,
            self::Issued, self::Transferred => Heroicon::OutlinedArrowUturnRight,
            self::ReturnedUnopened => Heroicon::OutlinedArrowUturnLeft,
            self::Reserved, self::ReservationCleared => Heroicon::OutlinedMapPin,
            self::Expired => Heroicon::OutlinedExclamationTriangle,
            self::Discarded => Heroicon::OutlinedNoSymbol,
            self::Moved => Heroicon::OutlinedArrowsRightLeft,
        };
    }

    /** R4.2.4: the two screening outcome actions. */
    public function isScreening(): bool
    {
        return in_array($this, [self::PassedScreening, self::FailedScreening], true);
    }

    /** R4.2.5: the two crossmatch outcome actions. */
    public function isCrossmatching(): bool
    {
        return in_array($this, [self::PassedCrossmatching, self::FailedCrossmatching], true);
    }
}
