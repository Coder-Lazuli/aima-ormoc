<?php

namespace App\Http\Controllers;

use App\Services\BloodRequests\PublicRequestProgress;
use App\Services\BloodRequests\PublicRequestRead;
use App\Services\PublicFacilityRead;
use App\Support\MarkedQrCode;
use App\Support\RequestShare;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * R7.4's public/donor request tier, addressed by reference.
 *
 * No account is required and none is checked. That is the requirement, not an
 * oversight: the aggregate card is the only mechanism by which a patient's
 * family is told whether help is still needed, and requiring an account would
 * mean the people with the least access to the system are the ones who cannot
 * ask. It is also why the payload is fixed - an authenticated admin or facility
 * staff member opening this URL gets exactly the anonymous card, since
 * nothing here branches on who is signed in.
 *
 * Published pending requests from active facilities are also publicly discoverable.
 * Patient identity, individual donation outcomes and slot details stay private.
 */
class PublicRequestController extends Controller
{
    public function index(Request $request, PublicRequestRead $requests): Response|RedirectResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', 'string', 'in:all,O+,O-,A+,A-,B+,B-,AB+,AB-'],
            'facility' => ['nullable', 'string', 'max:255'],
            'emergency' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'string', 'in:oldest,newest'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
        $filters = [
            'search' => trim($validated['search'] ?? ''),
            'type' => $validated['type'] ?? 'all',
            'facility' => $validated['facility'] ?? 'all',
            'emergency' => (bool) ($validated['emergency'] ?? false),
            'sort' => $validated['sort'] ?? 'oldest',
        ];
        $page = $requests->paginate($filters);

        if ($page->currentPage() > $page->lastPage()) {
            return redirect()->route('requests.index', [...$filters, 'page' => $page->lastPage()]);
        }

        return Inertia::render('open-requests', ['requests' => $page, 'filters' => $filters, 'facilities' => $requests->facilities()]);
    }

    public function show(string $reference, PublicRequestProgress $progress, PublicRequestRead $requests, PublicFacilityRead $facilities): Response
    {
        $card = $progress->published($reference);

        // One response for "no such reference" and "not published", so the URL
        // cannot be used to find out which references are real.
        abort_if($card === null, 404);

        // B136: the share preview is made from the same two reads as the page, so it never says more than the page does.
        $details = $requests->find($reference);

        return Inertia::render('request-progress', [
            'request' => $card,
            'details' => $details,
            'donationSites' => $facilities->donationSites(),
            // R5.5: the link that shares this card, or null once the request is done or cancelled.
            'shareUrl' => RequestShare::urlForReference($reference),
            // R8.1: the same reference, as a code a visitor can hold up to staff.
            // It encodes the permanent identifier only, never a snapshot, so a
            // stale screenshot resolves to the same record.
            'qr' => $this->qr($reference),
        ])->withViewData(['meta' => RequestShare::previewMeta($reference, $details, $card['donations_total'])]);
    }

    private function qr(string $reference): string
    {
        return MarkedQrCode::svg($reference);
    }
}
