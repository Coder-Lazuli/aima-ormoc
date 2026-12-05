<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\BloodRequestResource;
use App\Services\BloodRequests\PublicRequestRead;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class BloodRequestController extends Controller
{
    /**
     * Read the R7.4 aggregate for one already-known public request reference.
     *
     * Read through `PublicRequestRead`, the public request page's own reader: a request is shown only when it is
     * published and its facility is active (R3.1), a reference that is unpublished looks the same as one that does not
     * exist, and the patient, the slots and the handling facilities are never selected.
     *
     * @unauthenticated
     */
    public function show(string $reference, PublicRequestRead $requests): BloodRequestResource
    {
        $card = $requests->findForApi($reference) ?? throw new NotFoundHttpException('Blood request not found.');

        return new BloodRequestResource($card);
    }
}
