<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\FacilityResource;
use App\Services\PublicFacilityRead;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FacilityController extends Controller
{
    /**
     * The active blood service facilities with each one's live scarcity (R5.4), alphabetically.
     *
     * Read through `PublicFacilityRead`, the public pages' own reader, so the app and the web list the same facilities
     * (a suspended or decommissioned one is absent), publish the same contacts and hours, and decide a shortage by the
     * same rule (`ScarcityLabel`): at or below the threshold the count always shows, above it only when the facility
     * shows its figures, and nothing otherwise. A blood station says it does not take donations (R3.1).
     *
     * @unauthenticated
     */
    public function index(PublicFacilityRead $facilities): AnonymousResourceCollection
    {
        return FacilityResource::collection(
            collect($facilities->directory())
                ->map(fn (array $card): ?array => ($detail = $facilities->find($card['slug'])) === null
                    ? null
                    : [...$card, ...$detail])
                ->filter()
                ->values()
                ->map(fn (array $facility): FacilityResource => new FacilityResource($facility)),
        );
    }
}
