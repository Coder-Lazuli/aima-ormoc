<?php

namespace App\Actions;

use App\Enums\BloodRequestStatus;
use App\Enums\RequestUnitAction;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\BloodRequestMatchNotifier;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\BloodUnits\RequestStock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.1: staff broadcast a request they have determined is genuinely short,
 * making it visible network-wide and to the public tier.
 *
 * Three gates, all deliberate:
 *
 *  - Publishing is one-way. `published_at` is set once and never nulled; a
 *    published request that should stop being actionable is cancelled, not
 *    un-published, so there is no un-publish path here at all.
 *  - Only while PENDING. A request that is already covered or cancelled has
 *    nothing left to broadcast, and R5.1 keeps PENDING alive for as long as a
 *    single slot is still open, so this is the "at least one unit still
 *    needed" test.
 *  - Never for an unverified facility's patient. Such a request is created
 *    exclusively for one triggering donation or earmark (R5.2), so nothing
 *    else can ever fill it; broadcasting it would advertise a need no outside
 *    donor can act on. Structurally impossible, not merely discouraged.
 *
 * Only the requesting facility may publish: from_verified_bsf_id is the
 * facility administering the request, and the decision to ask the network is
 * that facility's, not a stranger's.
 *
 * R5.1 specifies no audit entry and no notification for publishing itself,
 * and R7.4 explicitly keeps the facility tier pull-only. It does leave an entry
 * in the request's own history (B68), a domain log, not an audit. R6.2's
 * BLOOD_REQUEST_MATCH is the one notification this action does fire, and only
 * because it is aimed at donors rather than at facilities - see below.
 */
class PublishBloodRequestAction
{
    public function __construct(
        private readonly BloodRequestVisibility $visibility,
        private readonly BloodRequestMatchNotifier $matchNotifier,
        private readonly RequestStock $stock,
    ) {}

    public function handle(BloodRequest $request, BsfStaffAccount $actor, ?int $baseVersion = null): BloodRequest
    {
        return DB::transaction(function () use ($request, $actor, $baseVersion): BloodRequest {
            $request = BloodRequest::query()
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($request, $baseVersion);

            if (! $this->visibility->actsOnRequests($actor)) {
                throw new AuthorizationException('Only active staff of an active verified facility can publish a blood request.');
            }

            if (! $this->visibility->isOwnFacility($request, $actor)) {
                throw ValidationException::withMessages([
                    'published_at' => 'Only the facility administering this request can publish it.',
                ]);
            }

            if ($request->published_at !== null) {
                throw ValidationException::withMessages([
                    'published_at' => 'This request is already published, and publishing is one-way.',
                ]);
            }

            if ($request->from_unverified_bsf_id !== null) {
                throw ValidationException::withMessages([
                    'published_at' => 'A request on behalf of an unverified facility\'s patient can never be published.',
                ]);
            }

            if ($request->status !== BloodRequestStatus::Pending) {
                throw ValidationException::withMessages([
                    'published_at' => sprintf(
                        'Only a request that is still pending can be published; this one is %s.',
                        $request->status->getLabel(),
                    ),
                ]);
            }

            // R5.1 (drafted, B186): a facility does not ask the network for what it holds on its own shelf.
            if (($stock = $this->stock->publishRefusal($request)) !== null) {
                throw ValidationException::withMessages(['published_at' => $stock]);
            }

            $request->update([
                'published_at' => now(),
                'published_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
                'version' => $request->version + 1,
            ]);

            $request->timeline()->create([
                'action' => RequestUnitAction::Published,
                'recorded_by' => $actor->getKey(),
                'description' => 'Published to the network.',
                'occured_at' => now(),
            ]);

            // R6.2: the BLOOD_REQUEST_MATCH round fires from exactly this
            // transition, so it sits inside the transaction - a rolled-back
            // publish takes the notification with it, and a committed one
            // cannot exist without the notification.
            //
            // ponytail: the publish action is the only writer of published_at
            // (the guard above makes re-publishing impossible, and no other
            // code path sets it), so a model observer would be machinery for a
            // second caller that does not exist. Add one when a second writer
            // does.
            $this->matchNotifier->notify($request);

            return $request;
        });
    }

    /**
     * Two facilities coordinating a request's fulfilment can easily hold a
     * stale version, and publishing is a one-way door, so a stale write is
     * refused rather than silently overwriting a newer state.
     */
    private function assertVersion(BloodRequest $request, ?int $baseVersion): void
    {
        if ($baseVersion !== null && (int) $baseVersion !== (int) $request->version) {
            throw ValidationException::withMessages([
                'version' => 'This record was modified by another user. Please refresh and try again.',
            ]);
        }
    }
}
