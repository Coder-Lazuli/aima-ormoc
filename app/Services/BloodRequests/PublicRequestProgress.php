<?php

namespace App\Services\BloodRequests;

use App\Models\BloodRequest;

/**
 * R7.4's public tier: a request's aggregate progress, answered for a
 * known reference, with no account required.
 *
 * This is the narrowest of the request's three audiences and the reason the
 * requirements confine it so tightly. A facility sees the request's slots, the
 * units behind them, and each other's inventory (R7.4's facility tier). The
 * public gets one card and a status word, because the only question being
 * answered is "does this patient still need help?" - a question that does not
 * require, and must not be able to obtain, who the patient is or which facility
 * is handling which slot.
 *
 * The allow-list is therefore structural rather than a filter applied to a
 * loaded model: nothing here selects a patient name, a slot row, a timeline, or
 * a handling facility, because no code path has them in hand to leak. Counts
 * arrive as withCount aggregates (see BloodRequest::scopeWithProgressCounts),
 * so a request's slots are counted in the database and never materialized.
 *
 * Publication is the only gate. An unpublished request is not merely hidden
 * from this page - it is indistinguishable from one that does not exist, so the
 * endpoint cannot be used to discover which references are real.
 *
 * @phpstan-type RequestCard array{reference: string, status: string, donations_needed: int, donations_ongoing: int, units_ready: int, donations_total: int}
 */
class PublicRequestProgress
{
    /**
     * R7.4-TAC: `needed_more = GREATEST(0, open_slots - ongoing_donations)`.
     *
     * The floor is the requirement's own, and it matters: donations in progress
     * are not slot-bound (R4.1 binds an attempt to the request, never to a
     * slot), so more donors can be mid-visit toward a request than there are
     * open slots. Without the floor that reports a negative number of people
     * still needed.
     */
    public function donationsNeeded(RequestCardCounts $counts): int
    {
        return max(0, $counts->openSlots - $counts->ongoingDonations);
    }

    /**
     * The card for a request already fetched through scopeWithProgressCounts().
     *
     * @return RequestCard
     */
    public function card(BloodRequest $request): array
    {
        $counts = new RequestCardCounts(
            openSlots: (int) $request->getAttribute('open_slots_count'),
            ongoingDonations: (int) $request->getAttribute('ongoing_donations_count'),
            readyUnits: (int) $request->getAttribute('ready_units_count'),
        );

        return [
            'reference' => (string) $request->getKey(),
            'status' => $request->status->getLabel(),
            'donations_needed' => $this->donationsNeeded($counts),
            'donations_ongoing' => $counts->ongoingDonations,
            'units_ready' => $counts->readyUnits,
            // B136: all the donations the request asks for, not the remainder. It moves only when staff change the slots.
            'donations_total' => (int) $request->getAttribute('total_slots_count'),
        ];
    }

    /**
     * The card for a published request, or null for one that is unknown or
     * unpublished.
     *
     * Both cases return null rather than differing, so an anonymous caller
     * cannot tell a reference that does not exist from one that is not yet
     * published. R7.4 is explicit that unpublished requests are not visible to
     * the public "until published", and that the public tier "answers a
     * specific, already-known request reference" - it is not a directory, so
     * there is nothing to gain from distinguishing the two.
     *
     * The status is returned whatever it is: R7.4 keeps a known published
     * reference available as the request's status changes, so a family holding
     * the reference keeps seeing "Done" or "Cancelled" rather than a 404 that
     * would read as "never existed".
     *
     * @return RequestCard|null
     */
    public function published(string $reference): ?array
    {
        $request = BloodRequest::query()
            ->select(['id', 'status'])
            ->published()
            ->whereKey($reference)
            ->withProgressCounts()
            ->first();

        return $request === null ? null : $this->card($request);
    }
}
