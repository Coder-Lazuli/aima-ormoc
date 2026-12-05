<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum BloodRequestStatus: string implements HasColor, HasIcon, HasLabel
{
    case Pending = 'PENDING';
    case UnitsAssigned = 'UNITS_ASSIGNED';
    case UnitsOnSite = 'UNITS_ON_SITE';
    case Done = 'DONE';
    case Cancelled = 'CANCELLED';

    /** Whether the request is still going: waiting for units, or with units on their way or on site. Done and cancelled are over. */
    public function isOngoing(): bool
    {
        return ! in_array($this, [self::Done, self::Cancelled], true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::UnitsAssigned => 'Units assigned',
            self::UnitsOnSite => 'Units on site',
            self::Done => 'Done',
            self::Cancelled => 'Cancelled',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::UnitsAssigned => 'info',
            self::UnitsOnSite, self::Done => 'success',
            self::Cancelled => 'danger',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Pending => Heroicon::OutlinedClock,
            self::UnitsAssigned => Heroicon::OutlinedClipboardDocumentCheck,
            self::UnitsOnSite, self::Done => Heroicon::OutlinedCheckCircle,
            self::Cancelled => Heroicon::OutlinedNoSymbol,
        };
    }
}
