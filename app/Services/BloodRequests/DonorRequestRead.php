<?php

namespace App\Services\BloodRequests;

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Models\BloodRequest;
use App\Models\User;
use App\Services\Donors\DonorSelfServiceRead;
use App\Services\PublicFacilityRead;
use App\Support\RequestShare;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Authenticated donor allow-list; the public reference endpoint stays aggregate-only.
 *
 * @phpstan-type FeedEntry array{reference: string, status: string, status_code?: string, blood_type: string, rh_factor: string, donations_needed: int, donations_ongoing: int, units_ready: int, donations_total: int, is_emergency: bool, requesting_facility: string, requesting_facility_slug: ?string, requesting_facility_accepts_donations: ?bool, requesting_facility_logo_url: ?string, requesting_facility_initials: ?string}
 */
class DonorRequestRead
{
    public function query(): Builder
    {
        return BloodRequest::query()
            ->select(['id', 'status', 'published_at', 'blood_type', 'rh_factor', 'is_emergency', 'from_verified_bsf_id'])
            ->published()
            ->withProgressCounts()
            ->with('fromBsfVerified:id,bsf_id,slug,status,kind,logo_img', 'fromBsfVerified.bsf:id,full_name,display_name');
    }

    /** @return FeedEntry */
    public function card(BloodRequest $request): array
    {
        $facility = $request->fromBsfVerified;
        $discoverable = $facility?->status === BsfStatus::Active;

        return [
            ...app(PublicRequestProgress::class)->card($request),
            'blood_type' => (string) $request->blood_type,
            'rh_factor' => (string) $request->rh_factor,
            'is_emergency' => (bool) $request->is_emergency,
            'requesting_facility' => $discoverable ? $facility->getFilamentName() : 'Requesting facility unavailable',
            'requesting_facility_slug' => $discoverable ? $facility->slug : null,
            // R3.1: a blood bank takes donations and a blood station does not. A
            // donor who cannot tell which raised the request cannot tell
            // whether they can give blood there.
            'requesting_facility_accepts_donations' => $discoverable ? $facility->kind === BsfKind::BloodBank : null,
            // B99: the facility's mark goes with its name, so a facility that is withheld has neither.
            'requesting_facility_logo_url' => $discoverable ? $facility->logoUrl : null,
            'requesting_facility_initials' => $discoverable ? $facility->initials() : null,
        ];
    }

    /**
     * The requests this donor may open: published ones for their exact blood type and Rh, whatever their status, so a
     * request that has since closed stays readable by the donors it was for. A donor with no blood type on file may open
     * any published request. The donor panel's request page and the donor API both read it.
     *
     * @return Builder<BloodRequest>
     */
    public function queryFor(User $user): Builder
    {
        $donor = $user->donor()->first(['blood_type', 'rh_factor']);

        return $this->query()->when(
            $donor?->blood_type !== null,
            fn (Builder $query): Builder => $query
                ->where('blood_type', $donor->blood_type)
                ->where('rh_factor', $donor->rh_factor),
        );
    }

    /**
     * One request as this donor sees it, or null when it is not theirs to open: the card, the status code and when it
     * was published, and the link that shares it (null once closed).
     *
     * @return (FeedEntry&array{status_code: string, published_at: ?string, share_url: ?string})|null
     */
    public function findFor(User $user, string $reference): ?array
    {
        $request = $this->queryFor($user)->whereKey($reference)->first();

        if ($request === null) {
            return null;
        }

        return [
            ...$this->card($request),
            'status_code' => $request->status->value,
            'published_at' => $request->published_at?->toIso8601String(),
            'share_url' => RequestShare::urlForReference($reference),
        ];
    }

    /**
     * The blood banks to give at, with the requesting bank first and the rest nearest first from the donor's home
     * barangay (alphabetical when it has no pin). Banks only: a station cannot record donations.
     *
     * @return list<array<string, mixed>>
     */
    public function donationLocations(User $user, ?string $requestingSlug): array
    {
        [$requesting, $others] = collect(app(PublicFacilityRead::class)->donationSites(app(DonorSelfServiceRead::class)->homeCoordinates($user)))
            ->partition(fn (array $bank): bool => $bank['slug'] === $requestingSlug);

        return $requesting->concat($others)->values()->all();
    }

    /** @return LengthAwarePaginator<int, FeedEntry> */
    public function feedFor(User $user, int $perPage = 10, ?int $page = null): LengthAwarePaginator
    {
        $donor = $user->donor()->first(['blood_type', 'rh_factor']);

        return $this->query()
            ->inDonorFeedFor($donor?->blood_type, $donor?->rh_factor)
            ->paginate($perPage, ['*'], 'page', $page)
            ->through(fn (BloodRequest $request): array => $this->card($request));
    }

    /**
     * Every published request from a verified active facility, any blood type and status, oldest first with an id
     * tiebreak. The R7.4 all-requests list; the compatibility-scoped feed stays `feedFor`.
     *
     * @return LengthAwarePaginator<int, FeedEntry>
     */
    public function allFor(int $perPage = 10, ?int $page = null): LengthAwarePaginator
    {
        return $this->query()
            ->whereNull('from_unverified_bsf_id')
            ->whereHas('fromBsfVerified', fn (Builder $query): Builder => $query->where('status', BsfStatus::Active))
            ->oldest('requested_at')
            ->oldest('id')
            ->paginate($perPage, ['*'], 'page', $page)
            ->through(fn (BloodRequest $request): array => [
                ...$this->card($request),
                'status_code' => $request->status->value,
            ]);
    }

    public function suggestionCountFor(User $user): int
    {
        $donor = $user->donor()->first(['blood_type', 'rh_factor']);

        if ($donor?->blood_type === null || $donor->rh_factor === null) {
            return 0;
        }

        $requests = $this->query()
            ->inDonorFeedFor($donor->blood_type, $donor->rh_factor)
            ->havingRaw('open_slots_count > ongoing_donations_count')
            ->reorder();

        return DB::query()->fromSub($requests, 'matching_requests')->count();
    }
}
