<?php

namespace App\Http\Controllers;

use App\Support\BarangayReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Feeds the browser-side cascading address picker (R1.16): one province's
 * cities and their barangays per request. The browser keeps each answer, so a
 * province is fetched at most once per page.
 *
 * Open to any signed-in user (see the route): the answer is the public list of
 * places, and who may use a picker is decided by the form that holds it.
 */
class LocationController extends Controller
{
    public function province(Request $request): JsonResponse
    {
        $province = (string) $request->query('province', '');

        abort_unless(in_array($province, BarangayReference::provinces(), true), 404);

        return response()
            ->json(BarangayReference::provinceTree($province))
            ->header('Cache-Control', 'private, max-age=3600');
    }
}
