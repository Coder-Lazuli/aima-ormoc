<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\DonorRequestFeedRequest;
use App\Http\Resources\Api\DonorRequestResource;
use App\Http\Resources\Api\DonorRequestSummaryResource;
use App\Models\User;
use App\Services\BloodRequests\DonorRequestRead;
use App\Services\BloodRequests\RequestGuidance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DonorRequestController extends Controller
{
    /** The donor panel's Requests page shows ten to a page. */
    private const PER_PAGE = 10;

    /**
     * The open requests for the signed-in donor's exact blood type and Rh (R7.4's donor tier), the donor panel's own
     * feed: pending, from an active facility, emergencies first and then the oldest; every published request for a donor
     * with no blood type on file. Ten to a page; the donor panel offers no search or filters, so this takes only `page`.
     * The request's own page carries the rest.
     */
    public function index(DonorRequestFeedRequest $request, DonorRequestRead $requests): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        return DonorRequestSummaryResource::collection(
            $requests->feedFor($user, self::PER_PAGE, $request->validated('page')),
        );
    }

    /**
     * Every published request from a verified active facility, any blood type or status, oldest first and ten to a page
     * (R7.4's all-requests list). The compatibility-scoped feed above stays the donor's own tier.
     */
    public function all(DonorRequestFeedRequest $request, DonorRequestRead $requests): AnonymousResourceCollection
    {
        return DonorRequestSummaryResource::collection(
            $requests->allFor(self::PER_PAGE, $request->validated('page')),
        );
    }

    /**
     * A request the signed-in donor may open (R7.4's donor tier): one for their exact blood type and Rh, whatever its status,
     * as the donor panel's request page shows it. Carries what the donor's own situation means for it, the blood banks
     * they could give at (the requesting bank first, then nearest to their home) and the link that shares it. A request
     * that is unpublished, or that is for another blood type, is not found. The public reference lookup stays aggregate.
     */
    public function show(Request $request, string $reference, DonorRequestRead $requests, RequestGuidance $guidance): DonorRequestResource
    {
        /** @var User $user */
        $user = $request->user();
        $card = $requests->findFor($user, $reference) ?? throw new NotFoundHttpException('Blood request not found.');

        return new DonorRequestResource(
            $card,
            $guidance->for($user),
            $requests->donationLocations($user, $card['requesting_facility_slug']),
        );
    }
}
