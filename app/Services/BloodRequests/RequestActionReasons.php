<?php

namespace App\Services\BloodRequests;

use App\Enums\BloodRequestStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Services\BloodUnits\RequestStock;

/**
 * B92: why an action on a blood request cannot be done right now, for the page's disabled buttons and their tooltips.
 *
 * The policies answer who may (role, the requesting facility, never a paper request), and a button for someone who may
 * not is hidden. This answers what the request's state allows. The actions re-check the same rules and refuse with
 * their own messages, so this is only what the button says, not the enforcement.
 */
class RequestActionReasons
{
    public static function publish(BloodRequest $request): ?string
    {
        if ($request->status !== BloodRequestStatus::Pending) {
            return 'Only a pending request can be published.';
        }

        // R5.1 (drafted, B186): not while this facility holds stock that could fill an open slot.
        return app(RequestStock::class)->publishRefusal($request);
    }

    /** Nothing to cancel once every slot is cancelled, issued or handed over. */
    public static function cancel(BloodRequest $request): ?string
    {
        return $request->units->contains(fn (BloodRequestUnit $slot): bool => $slot->status->canBeCancelled())
            ? null
            : 'Nothing is left to cancel.';
    }

    /** The emergency flag of a request that is over means nothing. */
    public static function emergency(BloodRequest $request): ?string
    {
        return in_array($request->status, [BloodRequestStatus::Done, BloodRequestStatus::Cancelled], true)
            ? 'This request is closed.'
            : null;
    }

    /**
     * R5.1 (drafted, B175): the blood type of a request is changed only while nothing was done about it: not closed, not published (donors
     * were told the type), no unit linked to a slot and no donation under way for it. After that the request is cancelled and made again.
     */
    public static function bloodType(BloodRequest $request): ?string
    {
        if (! $request->status->isOngoing()) {
            return 'This request is closed.';
        }

        if ($request->published_at !== null) {
            return 'A published request keeps its blood type, as donors were told it. Cancel it and make another.';
        }

        if ($request->units->contains(fn (BloodRequestUnit $slot): bool => ! in_array($slot->status, [RequestUnitStatus::Pending, RequestUnitStatus::Cancelled], true))) {
            return 'A unit is already linked to this request. Release it first.';
        }

        if ($request->ongoingAttempts()->exists()) {
            return 'A donation is under way for this request.';
        }

        return null;
    }

    public static function viewMatchingStock(bool $anySlotWaiting): ?string
    {
        return $anySlotWaiting ? null : 'No slot is waiting for a unit.';
    }

    public static function viewMatchingDonors(BloodRequest $request): ?string
    {
        return $request->status === BloodRequestStatus::Pending ? null : 'This request is no longer pending.';
    }
}
