<?php

namespace App\Http\Controllers;

use App\Services\PublicFacilityRead;
use Inertia\Inertia;
use Inertia\Response;

/**
 * R5.4's public facility directory and detail, with live scarcity.
 *
 * No account is required and none is checked, for the same reason R7.4's
 * request card is open: the audience for "where can I donate, and what is
 * actually needed" is a person deciding whether to travel across town, and that
 * decision cannot wait for them to sign in.
 *
 * Scarcity is computed on read by the shared {@see PublicFacilityRead}, which
 * delegates every threshold decision to the same FacilityScarcity the staff and
 * peer surfaces use. Nothing here caches, so the page reflects the shelf as it
 * is at the moment it is opened.
 */
class PublicFacilityController extends Controller
{
    public function index(PublicFacilityRead $facilities): Response
    {
        return Inertia::render('facilities', [
            'facilities' => $facilities->directory(),
        ]);
    }

    /**
     * @param  string  $slug  BsfVerified's own route key, so the URL is the
     *                        facility's readable name rather than a numeric id.
     */
    public function show(string $slug, PublicFacilityRead $facilities): Response
    {
        $facility = $facilities->find($slug);

        // One answer for "no such facility" and "not active", so the URL cannot
        // be used to find out which slugs exist behind a hidden status.
        abort_if($facility === null, 404);

        return Inertia::render('facility-detail', [
            'facility' => $facility,
        ]);
    }
}
