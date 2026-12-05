<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum DeferralSeverity: string implements HasColor, HasIcon, HasLabel
{
    case Temporary = 'TEMPORARY';
    case Indefinite = 'INDEFINITE';
    case Permanent = 'PERMANENT';

    /**
     * How long a TEMPORARY deferral runs before the donor is eligible again
     * unaided (R4.4/R6.3's eligibility derivation reads deferred_until).
     *
     * Lives here rather than on either deferral-recording action so R4.1's
     * mid-visit deferral and R4.2.4's screening-failure deferral cannot drift
     * apart on a number neither requirement states.
     */
    public const TEMPORARY_DAYS = 90;

    public function isTemporary(): bool
    {
        return $this === self::Temporary;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Temporary => 'Temporary',
            self::Indefinite => 'Indefinite',
            self::Permanent => 'Permanent',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Temporary => 'warning',
            self::Indefinite => 'danger',
            self::Permanent => 'danger',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Temporary => Heroicon::OutlinedClock,
            self::Indefinite, self::Permanent => Heroicon::OutlinedExclamationTriangle,
        };
    }
}
