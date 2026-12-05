<?php

namespace App\Enums;

use Carbon\CarbonInterface;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * R4.2.4, B76: what staff other than a recording bank's administrators see of a donation's screening. The five markers
 * are never shown without a reveal, so every view says only passed or failed. Derived, not stored: it is read from
 * `final_screened_at` and the markers, on a unit and on the record a facility keeps at a handover.
 */
enum ScreeningResult: string implements HasColor, HasLabel
{
    case Passed = 'PASSED';
    case Failed = 'FAILED';

    /**
     * Null while the donation has not been screened. A screened donation passed when all five markers are recorded
     * non-reactive; anything else is a failure, including one recorded without naming the reactive tests (its markers
     * stay null, RecordScreeningResultAction).
     *
     * @param  array<string, bool|null>  $markers  keyed by the ScreeningMarker value
     */
    public static function of(?CarbonInterface $screenedAt, array $markers): ?self
    {
        if ($screenedAt === null) {
            return null;
        }

        foreach (ScreeningMarker::cases() as $marker) {
            if (($markers[$marker->value] ?? null) !== false) {
                return self::Failed;
            }
        }

        return self::Passed;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Passed => 'Passed',
            self::Failed => 'Failed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Passed => 'success',
            self::Failed => 'danger',
        };
    }
}
