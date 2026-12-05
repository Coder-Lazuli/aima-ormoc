<?php

namespace App\Http\Controllers\Api;

use App\Actions\ReportLiveLocationAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ReportLocationRequest;
use App\Http\Resources\Api\LocationSharingResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * R2.4, R2.8: the donor's live location sharing, on the donor panel's own readers and actions. Turning it on or off is
 * `POST /donor/consent/live-location`.
 */
class LocationSharingController extends Controller
{
    /**
     * Whether sharing is on. Nothing about where the donor is or when it was shared: sharing is a plain toggle.
     */
    public function show(Request $request): LocationSharingResource
    {
        /** @var User $user */
        $user = $request->user();

        return new LocationSharingResource($user->donorAccount?->liveTrackingConsent()->exists() ?? false);
    }

    /**
     * Report the device's position. Only the nearest barangay is kept: the position is not stored, returned or audited.
     * A position outside the Philippines is refused (422), as is a report while sharing is off. A location is stored at
     * most once an hour per donor: a report within the hour of the last one is accepted and changes nothing, with no
     * message. Ten a minute at most, as an anti-abuse cap.
     */
    public function report(ReportLocationRequest $request, ReportLiveLocationAction $report): LocationSharingResource
    {
        /** @var User $user */
        $user = $request->user();
        $account = $user->donorAccount;

        if ($account === null || ! $report->handle($account, (float) $request->validated('latitude'), (float) $request->validated('longitude'))) {
            throw ValidationException::withMessages(['consent' => 'Location sharing is not turned on.']);
        }

        // The report was accepted, so sharing is on. The answer says nothing about the place.
        return new LocationSharingResource(true);
    }
}
