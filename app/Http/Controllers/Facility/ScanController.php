<?php

namespace App\Http\Controllers\Facility;

use App\Http\Controllers\Controller;
use App\Services\Scan\ScanResolver;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * R8.1 (B160, drafted): what the header's Scan window asks. The window is plain markup, so the / key opens it with nothing sent
 * to the server; only the code is. The answer is the page to open, a question (a DIN needs its product code) or nothing found
 * (ScanResolver), for the signed-in staff member's facility only.
 */
class ScanController extends Controller
{
    public function __invoke(Request $request, ScanResolver $scans): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'product_code' => ['nullable', 'string', 'max:32'],
        ]);

        $staff = Filament::auth()->user()?->bsfStaffAccount;

        abort_if($staff === null, 403);

        $result = $scans->resolve($data['code'], $data['product_code'] ?? null, $staff);

        return response()
            ->json(['outcome' => $result->outcome, 'kind' => $result->kind, 'url' => $result->url])
            ->header('Cache-Control', 'no-store');
    }
}
