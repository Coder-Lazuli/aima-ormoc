<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.6: the 30-minute window a unit may be handed back in.
 *
 * One owner for the duration and for the lapse test, because two callers need
 * both and the requirement treats them as the same fact: the staff action that
 * records a return, and the scheduled job that resolves a unit nobody brought
 * back.
 *
 * The clock runs off the ISSUED row's `occured_at` and nothing else. `created_at`
 * would be wrong by exactly the amount staff backdate, and staff backdate
 * routinely — the same reason R4.2.8's recompute orders on `occured_at`.
 */
class IssuanceReturnWindow
{
    public const MINUTES = 30;

    public function issuedAt(BloodUnit $unit): ?Carbon
    {
        $row = $this->latestIssuedRow($unit);

        return $row?->occured_at;
    }

    /**
     * R4.2.6: the moment a return actually happened has to sit inside the window
     * the original issuance opened. A return outside it is not a late recording
     * of a real event, it is a different event.
     */
    public function assertInsideWindow(BloodUnit $unit, Carbon $occurredAt): void
    {
        $issuedAt = $this->issuedAt($unit);

        if ($issuedAt === null) {
            return;
        }

        $closes = $issuedAt->copy()->addMinutes(self::MINUTES);

        if ($occurredAt->lt($issuedAt) || $occurredAt->gt($closes)) {
            throw ValidationException::withMessages([
                'occurred_at' => sprintf(
                    'A unit can only be recorded as returned unopened within %d minutes of leaving storage.',
                    self::MINUTES,
                ),
            ]);
        }
    }

    /**
     * R4.2.6: units still sitting at ISSUED whose window has already closed.
     *
     * Idempotency rests on the status guard rather than on a row, because the
     * lapse writes no timeline row: once resolved the unit is no longer ISSUED,
     * so it drops out of this query. The `RETURNED_UNOPENED` arm additionally
     * covers a unit whose return was recorded and whose status was later
     * recomputed back onto this query's window.
     */
    public function lapsedQuery(): Builder
    {
        return BloodUnit::query()
            ->where('status', BloodUnitStatus::Issued->value)
            ->whereDoesntHave('timeline', fn (Builder $query): Builder => $query
                ->notVoided()
                ->where('action', BloodUnitAction::ReturnedUnopened->value))
            ->whereHas('timeline', fn (Builder $query): Builder => $query
                ->notVoided()
                ->where('action', BloodUnitAction::Issued->value)
                ->where('occured_at', '<=', now()->subMinutes(self::MINUTES)));
    }

    private function latestIssuedRow(BloodUnit $unit): ?BloodUnitTimeline
    {
        return $unit->timeline()
            ->notVoided()
            ->where('action', BloodUnitAction::Issued->value)
            ->orderByDesc('occured_at')
            ->orderByDesc('id')
            ->first();
    }
}
