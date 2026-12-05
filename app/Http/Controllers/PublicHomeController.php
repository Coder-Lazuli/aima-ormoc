<?php

namespace App\Http\Controllers;

use App\Models\BloodDrive;
use App\Services\BloodRequests\PublicRequestRead;
use App\Services\PublicLandingRead;
use App\Support\BloodDriveShare;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PublicHomeController extends Controller
{
    public function index(PublicLandingRead $landing, PublicRequestRead $requests): Response
    {
        return Inertia::render('welcome', [
            'drives' => $landing->drives(),
            'facilities' => $landing->facilities(),
            'openRequests' => $requests->preview(),
        ]);
    }

    public function bloodDrives(Request $request, PublicLandingRead $landing): Response|RedirectResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'date' => ['nullable', 'string', 'in:all,today,weekend,next7'],
            'sort' => ['nullable', 'string', 'in:soonest,latest'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
        $filters = ['search' => trim($validated['search'] ?? ''), 'date' => $validated['date'] ?? 'all', 'sort' => $validated['sort'] ?? 'soonest'];
        $drives = $landing->paginatedDrives($filters['search'], $filters['date'], $filters['sort']);

        if ($drives->currentPage() > $drives->lastPage()) {
            return redirect()->route('blood-drives.index', [...$filters, 'page' => $drives->lastPage()]);
        }

        return Inertia::render('blood-drives', [
            'drives' => $drives,
            'filters' => $filters,
        ]);
    }

    public function bloodDrive(int $drive, PublicLandingRead $landing): Response
    {
        $details = $landing->findDrive($drive);

        abort_if($details === null, 404);

        $share = BloodDriveShare::links($drive);

        return Inertia::render('blood-drive-detail', ['drive' => $details, 'share' => $share])
            ->withViewData(['meta' => BloodDriveShare::previewMeta(
                $details,
                $share['publicUrl'],
                filled($details['banner_url']) ? BloodDrive::query()->find($drive)?->bannerSize() : null,
            )]);
    }
}
