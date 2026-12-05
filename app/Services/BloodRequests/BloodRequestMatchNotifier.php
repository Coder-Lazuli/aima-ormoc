<?php

namespace App\Services\BloodRequests;

use App\Enums\AccountRole;
use App\Models\BloodRequest;
use App\Models\Donor;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;

/**
 * R6.2: tell the donors a published blood request actually concerns.
 *
 * One shot, from the publish transition, and never re-evaluated. A donor who
 * becomes eligible or newly compatible while the request is still open is not
 * caught up - their own eventual R6.3 reminder is considered enough of a nudge
 * to check the app themselves. That is the requirement's decision, not an
 * omission: an ongoing matcher would re-run forever against a request nobody
 * can close.
 *
 * Bulk targeting is the intended shape, not a shortcut: the audience is
 * computed once at publication and written as `notification_audience` rows,
 * one per recipient, because read state is inherently per user.
 */
class BloodRequestMatchNotifier
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function notify(BloodRequest $request): void
    {
        $recipients = Donor::query()
            ->matchableForPublishedRequest($request)
            ->with('user')
            ->get()
            ->map(fn (Donor $donor): ?NotificationRecipient => $donor->user === null
                ? null
                : new NotificationRecipient($donor->user, AccountRole::Donor))
            ->filter()
            ->values()
            ->all();

        if ($recipients === []) {
            return;
        }

        $this->notifications->create(
            code: 'BLOOD_REQUEST_MATCH',
            payload: [
                // R7.4: the reference and the type are what a donor can act on.
                // The patient's identity is not in the payload under any key -
                // a donor is not the requesting facility.
                'message' => sprintf(
                    'A published blood request needs %s %s blood. Reference %s.',
                    $request->blood_type,
                    $request->rh_factor === 'POSITIVE' ? 'positive' : 'negative',
                    $request->getKey(),
                ),
                'request_id' => $request->getKey(),
            ],
            recipients: $recipients,
        );
    }
}
