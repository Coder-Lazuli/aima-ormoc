<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The two ways a contact-claim conflict is settled during R1.4. A stale claim
 * (older than 24h) is overridden directly; a fresh claim is settled by a
 * one-time code sent to the contested contact itself, which whoever receives
 * and enters it correctly wins. Both release the prior unverified claim; the
 * method only records why, for the audit trail.
 */
enum ContactConflictMethod: string implements HasLabel
{
    case Stale = 'stale';
    case Otp = 'otp';

    public function getLabel(): string
    {
        return match ($this) {
            self::Stale => 'Staleness override (claim older than 24h)',
            self::Otp => 'One-time code sent to the contact itself',
        };
    }
}
