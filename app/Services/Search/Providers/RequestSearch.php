<?php

namespace App\Services\Search\Providers;

use App\Enums\BloodRequestStatus;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Services\BloodRequests\BloodRequestVisibility;
use App\Services\Search\SearchGroup;
use App\Services\Search\SearchProvider;
use App\Services\Search\SearchResult;
use App\Services\Search\SearchTerm;
use App\Support\ShortCode;
use Illuminate\Database\Eloquent\Builder;

/**
 * R8.3, R7.4 (drafted, B168): blood requests, by reference, in the two groups the sidebar has: Our Requests (the facility's own, also
 * found by the patient's or the physician's name) and Network Requests (another facility's published ones, by reference only, as its
 * list shows no patient or physician, R7.4). The set is the one the request lists use (BloodRequestVisibility), so a private request of
 * another facility is never found. A blood type (A+, O-) finds the requests asking for it, the open ones first.
 */
abstract class RequestSearch implements SearchProvider
{
    public function __construct(private readonly BloodRequestVisibility $visibility) {}

    /** True for the facility's own requests, false for the network's. */
    abstract protected function own(): bool;

    abstract protected function key(): string;

    /** The list that holds every match: Our Requests or Network Requests. */
    abstract protected function listUrl(string $search): string;

    public function search(BsfStaffAccount $staff, SearchTerm $term, int $limit): ?SearchGroup
    {
        if (! BloodRequestResource::canViewAny()) {
            return null;
        }

        $facility = (int) $staff->bsf_verified_id;
        $bloodType = $term->bloodType();

        $query = $this->visibility->scopeVisibleTo(BloodRequest::query(), $staff)->with('fromBsfVerified');

        $this->own()
            ? $query->where('from_verified_bsf_id', $facility)
            : $query->where('from_verified_bsf_id', '!=', $facility);

        if ($bloodType !== null) {
            $query->where('blood_type', $bloodType['type'])->where('rh_factor', $bloodType['rh'])
                ->orderByRaw('status in (?, ?, ?) desc', [BloodRequestStatus::Pending->value, BloodRequestStatus::UnitsAssigned->value, BloodRequestStatus::UnitsOnSite->value]);
        } else {
            $query->where(function (Builder $match) use ($term): void {
                $match->where('id', 'like', $term->startsWith());

                if ($this->own()) {
                    $match->orWhere(function (Builder $named) use ($term): void {
                        foreach ($term->words as $word) {
                            $named->where(fn (Builder $any): Builder => $any
                                ->where('patient_name', 'like', $term->contains($word))
                                ->orWhere('physician', 'like', $term->contains($word)));
                        }
                    });
                }
            });
        }

        $found = $query->orderByDesc('requested_at')->limit($limit + 1)->get();

        if ($found->isEmpty()) {
            return null;
        }

        return new SearchGroup(
            $this->key(),
            $this->label(),
            $found->take($limit)->map(fn (BloodRequest $request): SearchResult => new SearchResult(
                'Request '.ShortCode::of((string) $request->getKey()),
                $this->subtitle($request),
                BloodRequestResource::getUrl('view', ['record' => $request]),
            ))->values()->all(),
            $found->count() > $limit && $bloodType === null ? $this->listUrl($term->raw) : null,
        );
    }

    /** Own: the patient, then blood type and status. The network's: the facility, blood type and status. */
    private function subtitle(BloodRequest $request): string
    {
        $who = $this->own()
            ? BloodRequestDisplay::patientName($request)
            : (string) $request->fromBsfVerified?->getFilamentName();

        return collect([$who, BloodRequestDisplay::bloodType($request), BloodRequestDisplay::statusLabel($request)])->filter()->implode(' · ');
    }
}
