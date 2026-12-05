<?php

namespace App\Support\Progression;

use Filament\Support\Icons\Heroicon;

/**
 * Where one step of a record's progression stands: done, the one it is on, still ahead, or never reached because the record
 * ended first. The look of each (icon and colour) is decided here once, for every progression shown.
 */
enum ProgressionState: string
{
    case Done = 'done';
    case Current = 'current';
    case Upcoming = 'upcoming';
    case NotReached = 'not_reached';

    public function icon(): ?Heroicon
    {
        return match ($this) {
            self::Done => Heroicon::OutlinedCheckCircle,
            self::Current => Heroicon::OutlinedClock,
            self::Upcoming, self::NotReached => null,
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Done => 'success',
            self::Current => 'info',
            self::Upcoming, self::NotReached => 'gray',
        };
    }

    /** A step still ahead or never reached is shown muted. */
    public function isMuted(): bool
    {
        return $this === self::Upcoming || $this === self::NotReached;
    }
}
