<?php

namespace App\Filament\Facility\Resources\BloodRequests;

use App\Enums\BloodRequestStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;

/**
 * The facts a blood request is rendered from, on more than one screen.
 *
 * They live here rather than inline so the list column and the detail entry
 * cannot drift: a request whose publish state reads "Private" on one screen and
 * "Not published" on the other is worse than either.
 */
class BloodRequestDisplay
{
    /**
     * R5.2: a slot matches on the exact (type, rh_factor) pair, so the pair is
     * one fact and reads as one - in the notation blood banks already use on a
     * bag label.
     */
    public static function bloodType(BloodRequest $record): string
    {
        return self::bloodTypeFor((string) $record->blood_type, (string) $record->rh_factor);
    }

    /**
     * The same notation for a bare (type, rh_factor) pair, so a linked unit's
     * type in the slot modal reads identically to the request's own.
     */
    public static function bloodTypeFor(string $type, string $rhFactor): string
    {
        return sprintf('%s%s', $type, $rhFactor === 'POSITIVE' ? '+' : '-');
    }

    /**
     * R5.1: a request still open (pending, units assigned or on site) that is an emergency reads "Pending
     * Emergency"; once it is done or cancelled the flag no longer matters and the status stands alone.
     */
    private static function isOpenEmergency(BloodRequest $record): bool
    {
        return $record->is_emergency
            && in_array($record->status, [BloodRequestStatus::Pending, BloodRequestStatus::UnitsAssigned, BloodRequestStatus::UnitsOnSite], true);
    }

    public static function statusLabel(BloodRequest $record): string
    {
        return $record->status->getLabel().(self::isOpenEmergency($record) ? ' Emergency' : '');
    }

    public static function statusColor(BloodRequest $record): string
    {
        return self::isOpenEmergency($record) ? 'danger' : $record->status->getColor();
    }

    /**
     * R5.1: a request starts private to its facility and publishing is the
     * one-way door that opens it network-wide. "Private" is the state, and it
     * is the word the list's Visibility filter uses.
     */
    public static function publishLabel(BloodRequest $record): string
    {
        return $record->published_at === null ? 'Private' : 'Published';
    }

    /**
     * R5.1: every request is patient-directed, so the patient is how the
     * requesting facility identifies it.
     *
     * R2.7's anonymizing scrub nulls the name ten years on: it reads as empty,
     * and the list shows its "Anonymized" placeholder.
     */
    public static function patientName(BloodRequest $record): string
    {
        return (string) $record->patient_name;
    }

    private static function pendingSlotCount(BloodRequest $record): int
    {
        return $record->units->filter(fn ($slot): bool => $slot->status === RequestUnitStatus::Pending)->count();
    }

    /**
     * R5.1: status is derived from the slots, so the slot picture is the real
     * state.
     *
     * Keyed on the derived status rather than on the raw slot mix, because the
     * derived status is the only thing R5.1 actually defines, and the "n of n"
     * phrasing then falls out when it happens to be true instead of being
     * asserted separately. Keyed the other way, the two commonest live states -
     * one slot still open of three delivered, two on site and one in a van -
     * would have no wording at all.
     */
    public static function slotProgress(BloodRequest $record): string
    {
        // A cancelled slot is no longer part of what the request needs, so it is not counted: "1 of 2 still needed"
        // with a third slot cancelled. A cancelled request alone speaks of its cancelled slots.
        $slots = $record->status === BloodRequestStatus::Cancelled
            ? $record->units
            : $record->units->reject(fn ($slot): bool => $slot->status === RequestUnitStatus::Cancelled);
        $total = $slots->count();

        return match ($record->status) {
            // R5.1: a verified request is DONE once every slot is issued, while
            // an unverified-facility one is DONE once every unit has been handed
            // off the system instead - which "issued" would misname.
            BloodRequestStatus::Done => sprintf('%d %s', $total, match (true) {
                $record->from_unverified_bsf_id !== null => self::plural($total, 'slot transferred', 'slots transferred'),
                default => self::plural($total, 'slot issued', 'slots issued'),
            }),
            // R5.1: CANCELLED covers every *remaining* slot - already-issued
            // ones are unaffected. So the whole count is the cancelled count
            // only while nothing has gone out yet; on [ISSUED, CANCELLED] it
            // would claim a unit was cancelled that was in fact handed over.
            BloodRequestStatus::Cancelled => self::cancelledSlotProgress($record, $total),
            // Units assigned or on site: how many have arrived (R5.2's isOnSiteOrLater()), since an assigned unit may
            // still be screening, waiting for pickup or in transit.
            BloodRequestStatus::UnitsAssigned, BloodRequestStatus::UnitsOnSite => sprintf(
                '%d of %d on site',
                $slots->filter(fn ($slot): bool => $slot->status->isOnSiteOrLater())->count(),
                $total,
            ),
            // R5.1-EX4: PENDING persists while any slot is unassigned.
            BloodRequestStatus::Pending => sprintf('%d of %d still needed', self::pendingSlotCount($record), $total),
        };
    }

    /**
     * R5.1: "all remaining (not-yet-issued) slots are cancelled; already-issued
     * slots are unaffected" - so a CANCELLED request is not necessarily a
     * wholly-cancelled one, and counting every slot as cancelled would overstate
     * it by however many units already went out.
     *
     * The two shapes only differ when something was issued, so the common
     * all-cancelled request keeps the wording it always had.
     */
    private static function cancelledSlotProgress(BloodRequest $record, int $total): string
    {
        $cancelled = $record->units->filter(
            fn ($slot): bool => $slot->status === RequestUnitStatus::Cancelled,
        )->count();

        return $cancelled === $total
            ? sprintf('%d %s', $total, self::plural($total, 'slot cancelled', 'slots cancelled'))
            : sprintf('%d of %d cancelled', $cancelled, $total);
    }

    private static function plural(int $count, string $singular, string $plural): string
    {
        return $count === 1 ? $singular : $plural;
    }
}
