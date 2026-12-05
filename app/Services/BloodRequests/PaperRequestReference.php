<?php

namespace App\Services\BloodRequests;

use App\Enums\DonationAction;
use App\Models\BloodRequest;
use App\Models\BloodUnitTimeline;
use App\Models\DonationAttemptTimeline;
use App\Support\ShortCode;

/**
 * R5.2: an unverified facility's paper request is not on any request list: it is reached from the donation or the unit
 * it was made for. So the histories of both name it (this class writes the words), and the request names where it came
 * from (this class finds that), which keeps it findable after the donation or the unit has moved on.
 */
class PaperRequestReference
{
    /**
     * The request as a history line reads it: "Paper request 7f3a9c21...c92 of Outreach Station (patient Santos, Maria)".
     * The patient is the administering facility's alone (R7.4). Null for any request that is not a paper request, which
     * is on the request lists and needs no naming.
     */
    public function line(string|BloodRequest|null $request, ?int $viewerFacilityId): ?string
    {
        $request = is_string($request) ? BloodRequest::query()->with('fromBsfUnverified')->find($request) : $request;

        if ($request === null || $request->from_unverified_bsf_id === null) {
            return null;
        }

        $line = sprintf('Paper request %s of %s', ShortCode::of((string) $request->getKey()), $request->fromBsfUnverified?->display_name ?? 'an unverified facility');

        if ($viewerFacilityId !== null && (int) $request->from_verified_bsf_id === $viewerFacilityId) {
            $line .= sprintf(' (patient %s)', $request->patient_name);
        }

        return $line;
    }

    /**
     * The donation attempt the request was made at intake for, from the attempt's own first entry, which stays after the
     * attempt is pointed somewhere else.
     */
    public function attemptId(BloodRequest $request): ?int
    {
        $id = DonationAttemptTimeline::query()
            ->where('action', DonationAction::Applied->value)
            ->where('details->target->request_id', $request->getKey())
            ->value('donation_attempt_id');

        return $id === null ? null : (int) $id;
    }

    /** The unit the request was made for by an earmark: the first unit whose history names the request. */
    public function unitSerial(BloodRequest $request): ?string
    {
        return BloodUnitTimeline::query()
            ->where('request_id', $request->getKey())
            ->orderBy('id')
            ->value('blood_id');
    }
}
