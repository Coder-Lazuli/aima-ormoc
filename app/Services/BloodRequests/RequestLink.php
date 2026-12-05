<?php

namespace App\Services\BloodRequests;

use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Support\ShortCode;

/**
 * B62: a request as a log or a history names it, and where it opens. A paper request (R5.2) is on no list, so a history is
 * the way back to it: it is named by where it came from. A link is given only when the viewer's facility may open the
 * request (its own, or one published to the network); otherwise the name stands as plain text.
 */
class RequestLink
{
    public function __construct(
        private readonly PaperRequestReference $paper,
        private readonly BloodRequestVisibility $visibility,
    ) {}

    /**
     * @param  bool  $withPatient  whether the patient's name may be added to a paper request's line (the facility's own
     *                             histories); never in the Domain Log, which holds no names
     * @return array{label: string, url: string|null}|null null when there is no such request
     */
    public function for(string|BloodRequest|null $request, ?BsfStaffAccount $viewer, bool $withPatient): ?array
    {
        $request = is_string($request) ? BloodRequest::query()->with('fromBsfUnverified')->find($request) : $request;

        if ($request === null) {
            return null;
        }

        $label = $this->paper->line($request, $withPatient ? $viewer?->bsf_verified_id : null)
            ?? 'Blood request '.ShortCode::of((string) $request->getKey());

        return [
            'label' => $label,
            'url' => $viewer !== null && $this->visibility->mayView($request, $viewer)
                ? BloodRequestResource::getUrl('view', ['record' => $request->getKey()])
                : null,
        ];
    }
}
