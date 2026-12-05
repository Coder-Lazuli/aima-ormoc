<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/**
 * R4.2.10, R7.5: the events of a batch itself, as `blood_batch_timeline.action`. What happens to a unit in it is the
 * unit's own entry carrying the batch id (BloodUnitAction), so nothing is written twice.
 */
enum BloodBatchAction: string implements HasColor, HasIcon, HasLabel
{
    case Created = 'CREATED';
    case UnitsAdded = 'UNITS_ADDED';
    case UnitsRemoved = 'UNITS_REMOVED';
    case Dispatched = 'DISPATCHED';
    case Returned = 'RETURNED';
    case Closed = 'CLOSED';
    case Cancelled = 'CANCELLED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Created => 'Batch created',
            self::UnitsAdded => 'Units added',
            self::UnitsRemoved => 'Units removed',
            self::Dispatched => 'Handed to a courier',
            self::Returned => 'Returned to the sender',
            self::Closed => 'Batch closed',
            self::Cancelled => 'Batch cancelled',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Created, self::UnitsAdded => 'info',
            self::Dispatched => 'primary',
            self::Returned, self::UnitsRemoved => 'warning',
            self::Closed => 'success',
            self::Cancelled => 'gray',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Created, self::UnitsAdded => Heroicon::OutlinedArchiveBox,
            self::UnitsRemoved => Heroicon::OutlinedArchiveBoxXMark,
            self::Dispatched => Heroicon::OutlinedTruck,
            self::Returned => Heroicon::OutlinedArrowUturnLeft,
            self::Closed => Heroicon::OutlinedCheckCircle,
            self::Cancelled => Heroicon::OutlinedXCircle,
        };
    }
}
