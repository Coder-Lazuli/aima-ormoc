<?php

namespace App\Services\BloodRequests;

use App\Enums\BloodComponent;
use App\Enums\BloodRequestStatus;
use App\Enums\BsfStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BsfStaffAccount;
use App\Support\ShortCode;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.1, R4.2.7, R5.1: the open blood requests a facility can put a donation or a unit toward, for the
 * pickers in Record donation attempt and Reserve blood unit.
 *
 * "Open" means still pending with at least one slot waiting for a unit. A request on behalf of an
 * unverified facility is never offered (R5.2). What may be seen is R7.4's rule (BloodRequestVisibility):
 * the facility's own requests, and other facilities' once published. The two kinds are listed apart, as
 * Our Requests and Network Requests, because only the first may show the patient.
 *
 * It can be narrowed by blood type (a donor whose type is on record, or a unit) and by component (a unit).
 * The exact type and Rh pair is what a slot matches on (R5.2), not the wider compatibility chart.
 */
class OpenRequestFinder
{
    public const OURS = 'ours';

    public const NETWORK = 'network';

    public const GROUPS = [self::OURS, self::NETWORK];

    /** How many requests a group shows at first (a grid of three by three), and how many each "View more" adds. */
    public const FIRST_PAGE = 9;

    public const PAGE = 6;

    public function __construct(
        private readonly BloodRequestVisibility $visibility,
    ) {}

    /**
     * One page of a group, newest need first: emergencies, then the oldest request.
     *
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function page(BsfStaffAccount $staff, string $group, ?string $type, ?string $rhFactor, ?string $component, string $search = '', int $offset = 0): array
    {
        $query = $this->inGroup($this->base($staff, $type, $rhFactor, $component), $staff, $group);

        $needle = trim(mb_substr($search, 0, 100));

        if ($needle !== '') {
            $query = $this->matching($query, $group, '%'.addcslashes($needle, '\\%_').'%');
        }

        $total = (clone $query)->count();

        $requests = $query
            ->with(['fromBsfVerified', 'units' => fn ($slots) => $slots->where('status', RequestUnitStatus::Pending->value)])
            ->withCount('ongoingAttempts')
            ->orderByDesc('is_emergency')
            ->orderBy('requested_at')
            ->orderBy('id')
            ->offset(max(0, $offset))
            ->limit($offset <= 0 ? self::FIRST_PAGE : self::PAGE)
            ->get();

        return [
            'cards' => $requests->map(fn (BloodRequest $request): array => $this->card($request, $group))->values()->all(),
            'total' => $total,
        ];
    }

    /**
     * The request, if it is still one the pickers would offer with this narrowing; null otherwise.
     */
    public function find(BsfStaffAccount $staff, string $requestId, ?string $type, ?string $rhFactor, ?string $component): ?BloodRequest
    {
        return $this->base($staff, $type, $rhFactor, $component)
            ->whereKey($requestId)
            ->with('fromBsfVerified')
            ->first();
    }

    /**
     * One line naming a request, for a review: who it is for, its blood type and what is still needed.
     * The patient only for the facility's own request (R7.4).
     */
    public function label(BloodRequest $request, BsfStaffAccount $staff): string
    {
        $card = $this->card($request->loadMissing(['fromBsfVerified', 'units']), $this->isOurs($request, $staff) ? self::OURS : self::NETWORK);

        return $card['title'].' · '.$card['type'].' · '.$card['needs'];
    }

    /** @return Builder<BloodRequest> */
    private function base(BsfStaffAccount $staff, ?string $type, ?string $rhFactor, ?string $component): Builder
    {
        $query = BloodRequest::query()
            ->where('status', BloodRequestStatus::Pending->value)
            ->whereNull('from_unverified_bsf_id')
            // R3.1: a suspended facility's request is not offered to link to.
            ->whereHas('fromBsfVerified', fn (Builder $facility): Builder => $facility->where('status', BsfStatus::Active))
            ->whereHas('units', fn ($slots) => $slots
                ->where('status', RequestUnitStatus::Pending->value)
                ->when($component !== null, fn ($slots) => $slots->where('component', $component)))
            ->when($type !== null && $rhFactor !== null, fn (Builder $query) => $query
                ->where('blood_type', $type)
                ->where('rh_factor', $rhFactor));

        return $this->visibility->scopeVisibleTo($query, $staff);
    }

    /**
     * @param  Builder<BloodRequest>  $query
     * @return Builder<BloodRequest>
     */
    private function inGroup(Builder $query, BsfStaffAccount $staff, string $group): Builder
    {
        return $group === self::OURS
            ? $query->where('from_verified_bsf_id', $staff->bsf_verified_id)
            : $query->where('from_verified_bsf_id', '!=', $staff->bsf_verified_id);
    }

    /**
     * The reference in either group; the patient in our own only, so a search can never confirm a
     * patient of another facility (R7.4); the facility in the network's.
     *
     * @param  Builder<BloodRequest>  $query
     * @return Builder<BloodRequest>
     */
    private function matching(Builder $query, string $group, string $like): Builder
    {
        return $query->where(function (Builder $inner) use ($group, $like): void {
            $inner->where('id', 'like', $like);

            if ($group === self::OURS) {
                $inner->orWhere('patient_name', 'like', $like);

                return;
            }

            $inner->orWhereHas('fromBsfVerified', fn (Builder $facility): Builder => $facility
                ->where('display_name', 'like', $like)
                ->orWhereHas('bsf', fn (Builder $bsf): Builder => $bsf->where('full_name', 'like', $like)));
        });
    }

    private function isOurs(BloodRequest $request, BsfStaffAccount $staff): bool
    {
        return (int) $request->from_verified_bsf_id === (int) $staff->bsf_verified_id;
    }

    /**
     * The card of one request, as the picker draws it (the Review step draws it too): the group says whose view it is, so
     * another facility's request names the facility and never the patient (R7.4).
     *
     * @return array<string, mixed>
     */
    public function cardFor(BloodRequest $request, string $group): array
    {
        $request->loadMissing(['units', 'fromBsfVerified'])->loadCount('ongoingAttempts');

        return $this->card($request, $group);
    }

    /**
     * What the picker draws for one request. Its slots are the ones still waiting for a unit.
     *
     * @return array<string, mixed>
     */
    private function card(BloodRequest $request, string $group): array
    {
        $needs = $request->units
            ->filter(fn (BloodRequestUnit $slot): bool => $slot->status === RequestUnitStatus::Pending)
            ->countBy(fn (BloodRequestUnit $slot): string => (string) $slot->component);

        $needed = collect(BloodComponent::cases())
            ->filter(fn (BloodComponent $component): bool => $needs->has($component->value))
            ->map(fn (BloodComponent $component): string => $needs[$component->value].' '.$component->getLabel())
            ->implode(', ');

        // Every slot that is neither issued nor cancelled, filled or not: what the request asks for, which units added or taken
        // out do not change.
        $asked = $request->units
            ->reject(fn (BloodRequestUnit $slot): bool => in_array($slot->status, [RequestUnitStatus::Issued, RequestUnitStatus::Cancelled], true))
            ->countBy(fn (BloodRequestUnit $slot): string => (string) $slot->component);

        $total = collect(BloodComponent::cases())
            ->filter(fn (BloodComponent $component): bool => $asked->has($component->value))
            ->map(fn (BloodComponent $component): string => $asked[$component->value].' '.$component->getLabel())
            ->implode(', ');

        return [
            'id' => $request->getKey(),
            'title' => $group === self::OURS
                ? BloodRequestDisplay::patientName($request)
                : ($request->fromBsfVerified?->display_name ?? 'Another facility'),
            'type' => BloodRequestDisplay::bloodType($request),
            'needs' => $needed.' still needed',
            'total' => $total,
            'emergency' => (bool) $request->is_emergency,
            'requested' => $request->requested_at?->format('M j, Y'),
            'short' => ShortCode::of((string) $request->getKey()),
            'ongoing' => (int) ($request->ongoing_attempts_count ?? 0),
        ];
    }
}
