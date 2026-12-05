<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfVerified;
use App\Services\BloodRequests\UnverifiedRequestSettler;
use App\Services\Donations\BloodRequestSlotMatcher;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.8 - the one place a blood unit's expiry is decided and settled.
 *
 * Three callers share it so they cannot disagree about what "expired" means:
 * the scheduled sweep, the pages that fetch a single unit (or a request and its
 * units), and every action that would use a unit. A unit past its expiration is
 * moved to TO_DISCARD the first time any of them meets it, whichever comes
 * first, so nobody can issue, link or send an expired unit in the gap between
 * the clock passing and the sweep running.
 *
 * Expiry on the day but not yet in the hour is only a warning: staff decide
 * under their facility's policy whether to still use the unit.
 */
class BloodUnitExpiry
{
    /** B98: how far ahead a unit that is about to expire is brought to the facility's attention. */
    public const SOON_HOURS = 48;

    public function __construct(
        private readonly BloodUnitLifecycleService $lifecycle,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly BloodRequestStatusRecomputer $requests,
        private readonly IncomingReservationNotifier $incomingReservations,
        private readonly UnverifiedRequestSettler $unverified,
    ) {}

    /**
     * Statuses the clock does not reach: terminal ones, a unit already given
     * out (a late return must stay correctable), one already awaiting disposal,
     * and one in transit or outside the system, whose expiry is checked when it
     * is received (R4.2.7).
     *
     * @return list<string>
     */
    public static function exemptStatuses(): array
    {
        return collect(BloodUnitStatus::cases())
            ->filter(fn (BloodUnitStatus $status): bool => $status->isTerminal())
            ->push(
                BloodUnitStatus::Issued,
                BloodUnitStatus::IssuedUnreturned,
                BloodUnitStatus::InTransit,
                BloodUnitStatus::TransferredOutOfSystem,
                BloodUnitStatus::ToDiscard,
            )
            ->map(fn (BloodUnitStatus $status): string => $status->value)
            ->all();
    }

    /** B98: how long a unit has left, in whole minutes under an hour and in whole hours after. */
    public static function timeLeft(CarbonInterface $due): string
    {
        $minutes = max(1, (int) ceil(now()->diffInMinutes($due)));

        return $minutes < 60 ? $minutes.' min' : intdiv($minutes, 60).' h';
    }

    /**
     * Units whose expiration has passed and that nothing has settled yet.
     *
     * A unit that has ever had an EXPIRED entry was settled once, and a unit with
     * a standing DISCARDED entry is finished. A backdated correction may void an
     * EXPIRED entry, but the unit is not expired a second time: that would only
     * stack duplicate rows, and the guard in assertUsable() still refuses it.
     *
     * @return Builder<BloodUnit>
     */
    public function pastDue(): Builder
    {
        // BloodUnit::scopePastDue holds the clock: a unit's own expiration, and for a unit still waiting for its
        // donation's screening result, the expiration of the whole-blood unit it came from (B79).
        return BloodUnit::query()
            ->pastDue()
            ->whereDoesntHave('timeline', fn (Builder $query): Builder => $query
                ->where('action', BloodUnitAction::Expired->value))
            ->whereDoesntHave('timeline', fn (Builder $query): Builder => $query
                ->notVoided()
                ->where('action', BloodUnitAction::Discarded->value));
    }

    public function isPastDue(BloodUnit $unit): bool
    {
        $due = $unit->dueAt();

        return $due !== null
            && $due->isPast()
            && ! in_array($unit->status->value, self::exemptStatuses(), true);
    }

    /** Expires later today: only a warning, never a block. */
    public function expiresToday(BloodUnit $unit): bool
    {
        $due = $unit->dueAt();

        return $due !== null
            && $due->isFuture()
            && $due->isToday()
            && ! in_array($unit->status->value, self::exemptStatuses(), true);
    }

    /**
     * Move one unit to TO_DISCARD if it is past due, releasing the slot it
     * held. Runs in its own transaction, so it commits before the caller goes
     * on to refuse the unit - a refusal thrown inside the same transaction
     * would roll the settle back.
     *
     * @return bool whether this call settled it
     */
    public function settle(BloodUnit $unit): bool
    {
        if (! $this->isPastDue($unit)) {
            return false;
        }

        return DB::transaction(function () use ($unit): bool {
            $fresh = $this->pastDue()
                ->whereKey($unit->getKey())
                ->lockForUpdate()
                ->first();

            if ($fresh === null) {
                return false;
            }

            // When it became due: its own expiration, or for a unit still waiting for its donation's result, the
            // earlier moment the whole-blood unit expired (B79).
            $dueAt = $fresh->dueAt();
            $missedScreening = ! $dueAt->equalTo($fresh->expiration);

            $this->releaseLinkedSlot($fresh, 'The linked blood unit expired.', $dueAt);

            // R5.2: a bag that expires before it was processed ends the donation an unverified facility's request was
            // made for, so the slots that bag would have filled can never be filled and are cancelled with it.
            if ($fresh->status === BloodUnitStatus::Processing && $fresh->request_id !== null) {
                $request = BloodRequest::query()->whereKey($fresh->request_id)->first();

                if ($request?->from_unverified_bsf_id !== null) {
                    $this->unverified->cancelOpenSlots($request, null, 'The donation that created this request expired before it was processed.', $dueAt);
                }
            }

            // R4.2.7: a unit set aside for a facility (and not through a slot, which the release above ended) stops
            // being so when it expires, and that facility is told.
            $setAside = $fresh->destination_bsf_id === null
                ? null
                : BsfVerified::query()->where('bsf_id', $fresh->destination_bsf_id)->first();

            // R4.2.10: and a unit in a batch leaves it (the release above already took one off a request's batch).
            $batchId = $fresh->refresh()->batch_id;

            $this->lifecycle->record(
                $fresh,
                BloodUnitAction::Expired,
                // No actor marks the row system-triggered, as in `audits`.
                actor: null,
                attributes: $batchId === null ? [] : ['batch_id' => null],
                description: $missedScreening
                    ? 'Past the donation\'s expiration with no screening result; held for discard.'
                    : 'Past its expiration date; held for discard.',
                // The entry is dated when the unit actually expired, not when it
                // was noticed, so the log and any later correction order it right.
                occuredAt: $dueAt,
                batchId: $batchId,
            );

            if ($batchId !== null) {
                app(BatchMembership::class)->unitLeft($batchId, null);
            }

            if ($setAside !== null) {
                $this->incomingReservations->notifyWithdrawn($fresh, $setAside, 'The unit expired.');
            }

            $unit->refresh();

            return true;
        }, 3);
    }

    /**
     * R4.2.4, B79: settle every past-due unit of the unit's donation (the family of its `root_id`), the one that was
     * asked for included. A donation's result is due before its whole-blood unit expires, so once that has happened
     * the units still waiting for it are held for discard here, before anything tries to record the result. Called
     * outside an action's own transaction, like settle().
     */
    public function settleDonation(BloodUnit $unit): void
    {
        $this->pastDue()
            ->where('root_id', $unit->root_id ?? $unit->serial_number)
            ->get()
            ->each(fn (BloodUnit $member): bool => $this->settle($member));

        $unit->refresh();
    }

    /** Settle every past-due unit linked to a request, so its slots tell the truth. */
    public function settleLinkedTo(BloodRequest $request): void
    {
        $this->pastDue()
            ->where('request_id', $request->getKey())
            ->get()
            ->each(fn (BloodUnit $unit): bool => $this->settle($unit));
    }

    /**
     * Settle the unit, then refuse it if it is past its expiration. Called
     * before an action's own transaction, never inside it.
     *
     * @throws ValidationException
     */
    public function assertUsable(BloodUnit $unit): void
    {
        $this->settle($unit);

        if ($unit->expiration !== null && $unit->expiration->isPast()
            && ! in_array($unit->status->value, [
                BloodUnitStatus::Issued->value,
                BloodUnitStatus::IssuedUnreturned->value,
                BloodUnitStatus::InTransit->value,
                BloodUnitStatus::TransferredOutOfSystem->value,
            ], true)) {
            throw ValidationException::withMessages([
                'expiration' => 'This blood unit has expired and is held for discard.',
            ]);
        }
    }

    /**
     * A unit that expires, or is discarded, while linked can no longer fill its slot, so the slot
     * is released the same way a failed screening releases it (R4.2.1).
     */
    public function releaseLinkedSlot(BloodUnit $unit, string $reason, ?Carbon $occuredAt = null): void
    {
        $slot = $unit->request_unit_id === null ? null : $unit->requestUnit()->lockForUpdate()->first();

        if ($slot === null) {
            return;
        }

        $request = $slot->request()->first();

        $this->matcher->unlinkSlot(
            $slot,
            $unit,
            // The same entry for either kind of request: the slot's status follows the request's kind (back to
            // pending, or cancelled for an unverified facility's request), the history reads "Unit rejected".
            RequestUnitAction::UnitRejected,
            null,
            $reason,
            // R7.5-05: the slot's history reads the moment of the event that released it.
            occuredAt: $occuredAt,
        );

        if ($request !== null) {
            $this->requests->recompute($request);
        }
    }
}
