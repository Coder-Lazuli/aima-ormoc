<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Search\AdminUniversalSearch;
use App\Services\Search\SearchGroup;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * R8.3 (drafted, B168): the header search of the app administrator panel: what was typed in, the groups of matches the administrator
 * may see out. By POST, so a name typed never lands in an address or an access log; never cached; not audited. Behind the panel's
 * authentication and device trust, and rate limited, as the facility panel's is.
 */
class SearchController extends Controller
{
    public function __invoke(Request $request, AdminUniversalSearch $search): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'max:100']]);

        $user = Filament::auth()->user();

        abort_if($user === null || $user->appAdminAccount === null, 403);

        return response()
            ->json(['groups' => array_map(fn (SearchGroup $group): array => $group->toArray(), $search->search($data['q'], $user))])
            ->header('Cache-Control', 'no-store');
    }
}
