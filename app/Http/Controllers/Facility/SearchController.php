<?php

namespace App\Http\Controllers\Facility;

use App\Http\Controllers\Controller;
use App\Services\Search\SearchGroup;
use App\Services\Search\UniversalSearch;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * R8.3 (drafted, B168): the header search of the facility panel. It takes what staff typed and answers with the groups of matches they
 * may see, each with the page it opens. Sent by POST so what was typed (a patient's or a donor's name, say) never lands in an address
 * or an access log. Nothing is audited: a search is a look, not an action.
 *
 * Behind the panel's own authentication and device trust (the route is in the panel's tenant group) and rate limited, as the scan is.
 */
class SearchController extends Controller
{
    public function __invoke(Request $request, UniversalSearch $search): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'max:100']]);

        $staff = Filament::auth()->user()?->bsfStaffAccount;

        abort_if($staff === null, 403);

        return response()
            ->json(['groups' => array_map(fn (SearchGroup $group): array => $group->toArray(), $search->search($data['q'], $staff))])
            ->header('Cache-Control', 'no-store');
    }
}
