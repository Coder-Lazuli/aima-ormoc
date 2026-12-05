<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/**
 * R4.2.10: how far an open batch is from the courier, worked out from its units each time it is read and never stored
 * (like a unit's "Reserved"): waiting while any unit is not stored yet, ready when every one is.
 */
enum BloodBatchStage: string implements HasColor, HasIcon, HasLabel
{
    /** At least one unit is still in screening or processing: the batch cannot be handed to the courier. */
    case WaitingForScreening = 'WAITING_FOR_SCREENING';
    case ReadyForPickup = 'READY_FOR_PICKUP';

    public function getLabel(): string
    {
        return match ($this) {
            self::WaitingForScreening => 'Waiting for screening',
            self::ReadyForPickup => 'Ready for pickup',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::WaitingForScreening => 'warning',
            self::ReadyForPickup => 'success',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::WaitingForScreening => Heroicon::OutlinedClock,
            self::ReadyForPickup => Heroicon::OutlinedCheckCircle,
        };
    }
}
