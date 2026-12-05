<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * R3.8, R5.1 (drafted, B166): which of a facility's two lists a person is on. A physician is who a blood request names as having
 * ordered it; everyone else who does a step of a donation is Other Personnel. Both are named by staff the same way, from the list.
 */
enum PersonnelKind: string implements HasLabel
{
    case Other = 'OTHER';
    case Physician = 'PHYSICIAN';

    public function getLabel(): string
    {
        return match ($this) {
            self::Other => 'Other personnel',
            self::Physician => 'Physician',
        };
    }
}
