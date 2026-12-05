<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * R4.2.10: what a batch's units are set aside for. A batch has exactly one target.
 */
enum BloodBatchTarget: string implements HasLabel
{
    /** A facility's stock, verified or not. */
    case Facility = 'FACILITY';
    /** A blood request, each unit in a slot of it. */
    case Request = 'REQUEST';

    public function getLabel(): string
    {
        return match ($this) {
            self::Facility => 'Facility stock',
            self::Request => 'Blood request',
        };
    }
}
