<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/**
 * R4.2.10: what is stored of a batch's state. Whether an open batch is waiting for screening or ready for pickup is worked
 * out from its units (BloodBatch::stage()), never stored, so it cannot drift from them.
 */
enum BloodBatchStatus: string implements HasColor, HasIcon, HasLabel
{
    /** Before the courier has it: units can still be added, released or moved. */
    case Open = 'OPEN';
    /** A courier has it: the sender can no longer change it. */
    case InTransit = 'IN_TRANSIT';
    /** Every unit was received, returned or rejected, or the batch was handed outside the network. */
    case Closed = 'CLOSED';
    /** Emptied before it was dispatched. */
    case Cancelled = 'CANCELLED';

    public function getLabel(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::InTransit => 'In transit',
            self::Closed => 'Closed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::InTransit => 'info',
            self::Closed => 'success',
            self::Cancelled => 'gray',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Open => Heroicon::OutlinedArchiveBox,
            self::InTransit => Heroicon::OutlinedTruck,
            self::Closed => Heroicon::OutlinedCheckCircle,
            self::Cancelled => Heroicon::OutlinedXCircle,
        };
    }

    /** Whether the batch is still going somewhere: open, or with a courier. Closed and cancelled ones are over. */
    public function isActive(): bool
    {
        return in_array($this, [self::Open, self::InTransit], true);
    }

    /** Whether the sender may still change the batch (add, release or move units, dispatch it). */
    public function isChangeable(): bool
    {
        return $this === self::Open;
    }
}
