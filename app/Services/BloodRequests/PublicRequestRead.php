<?php

namespace App\Services\BloodRequests;

use App\Enums\BloodRequestStatus;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Models\BloodRequest;
use App\Models\BsfVerified;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Account-free discovery of approved request context and aggregate progress.
 *
 * @phpstan-import-type FeedEntry from DonorRequestRead
 */
class PublicRequestRead
{
    public function __construct(private readonly PublicRequestProgress $progress) {}

    /** @return Builder<BloodRequest> */
    private function query(): Builder
    {
        return BloodRequest::query()
            ->select(['id', 'status', 'published_at', 'blood_type', 'rh_factor', 'is_emergency', 'from_verified_bsf_id'])
            ->published()
            ->whereHas('fromBsfVerified', fn (Builder $facility): Builder => $facility->where('status', BsfStatus::Active))
            ->withProgressCounts()
            ->with('fromBsfVerified:id,bsf_id,slug,kind,logo_img', 'fromBsfVerified.bsf:id,display_name,full_name')
            ->oldest('requested_at')->oldest('id');
    }

    /** @return FeedEntry */
    private function card(BloodRequest $request): array
    {
        return [
            ...$this->progress->card($request),
            'blood_type' => (string) $request->blood_type,
            'rh_factor' => (string) $request->rh_factor,
            'is_emergency' => (bool) $request->is_emergency,
            'requesting_facility' => $request->fromBsfVerified->getFilamentName(),
            'requesting_facility_slug' => $request->fromBsfVerified->slug,
            'requesting_facility_accepts_donations' => $request->fromBsfVerified->kind === BsfKind::BloodBank,
            'requesting_facility_logo_url' => $request->fromBsfVerified->logoUrl,
            'requesting_facility_initials' => $request->fromBsfVerified->initials(),
        ];
    }

    /** @return list<FeedEntry> */
    public function preview(): array
    {
        return $this->query()->where('status', BloodRequestStatus::Pending)->limit(3)->get()
            ->map(fn (BloodRequest $request): array => $this->card($request))->all();
    }

    /**
     * @param  array{search: string, type: string, facility: string, emergency: bool, sort: string}  $filters
     * @return LengthAwarePaginator<int, FeedEntry>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = $this->query()->where('status', BloodRequestStatus::Pending);

        if ($filters['sort'] === 'newest') {
            $query->reorder('requested_at', 'desc')->orderByDesc('id');
        }

        if ($filters['search'] !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']).'%';
            $query->where(fn (Builder $matches): Builder => $matches
                ->whereRaw("blood_requests.id LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('fromBsfVerified.bsf', fn (Builder $facility): Builder => $facility->whereRaw("display_name LIKE ? ESCAPE '!'", [$pattern])));
        }

        if ($filters['type'] !== 'all') {
            $query->where('blood_type', substr($filters['type'], 0, -1))
                ->where('rh_factor', str_ends_with($filters['type'], '+') ? 'POSITIVE' : 'NEGATIVE');
        }

        if ($filters['facility'] !== 'all') {
            $query->whereHas('fromBsfVerified', fn (Builder $facility): Builder => $facility->where('slug', $filters['facility']));
        }

        if ($filters['emergency']) {
            $query->where('is_emergency', true);
        }

        return $query->paginate(12)->appends($filters)->through(fn (BloodRequest $request): array => $this->card($request));
    }

    /** @return list<array{slug: string, name: string}> */
    public function facilities(): array
    {
        return BsfVerified::query()->where('status', BsfStatus::Active)->orderBy('display_name')->get()
            ->map(fn (BsfVerified $facility): array => ['slug' => $facility->slug, 'name' => $facility->getFilamentName()])->all();
    }

    /** @return FeedEntry|null */
    public function find(string $reference): ?array
    {
        $request = $this->query()->whereKey($reference)->first();

        return $request === null ? null : $this->card($request);
    }

    /**
     * The same card for the donor API, which also reads the status as a code and shows when the request was published.
     * The public page's card is left as it is.
     *
     * @return (FeedEntry&array{status_code: string, published_at: ?string})|null
     */
    public function findForApi(string $reference): ?array
    {
        $request = $this->query()->whereKey($reference)->first();

        return $request === null ? null : [
            ...$this->card($request),
            'status_code' => $request->status->value,
            'published_at' => $request->published_at?->toIso8601String(),
        ];
    }
}
