<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodUnitAction;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Services\InventoryAvailability;
use Illuminate\Database\Eloquent\Builder;

/**
 * R4.2.7, R5.2, R4.2.10: the units Reserve units lists as the ones to choose from, by what they are reserved for. All three
 * start from the stock count's own rule (InventoryAvailability: held by the facility, stored, not reserved, not expired), so
 * the list, the count and the scan cannot disagree.
 *
 *  - another facility's stock: any of them;
 *  - a blood request: exactly its blood type and Rh, of a component with a slot still open (a unit that failed crossmatching
 *    against the request stays in the list, blocked, with the reason, R4.2.5);
 *  - an unverified facility's paper request: exactly the blood type it names, of any component.
 *
 * Units already added are left out, so the totals and the offsets stay right as the browser moves units between its lists.
 */
class ReservableUnitFinder
{
    /** How many units the list shows at first (five by two), and how many each "View more" adds (five by two again). */
    public const FIRST_PAGE = 10;

    public const PAGE = 10;

    public function __construct(
        private readonly InventoryAvailability $availability,
    ) {}

    /** @return Builder<BloodUnit> */
    public function stock(int|string $facilityId): Builder
    {
        return $this->availability->availableUnits($facilityId);
    }

    /**
     * @param  list<string>  $components  the components the request has an open slot for
     * @return Builder<BloodUnit>
     */
    public function forRequest(int|string $facilityId, string $type, string $rhFactor, array $components): Builder
    {
        return $this->stock($facilityId)
            ->where('type', $type)
            ->where('rh_factor', $rhFactor)
            ->whereIn('component', $components);
    }

    /** @return Builder<BloodUnit> */
    public function forGroup(int|string $facilityId, string $group): Builder
    {
        [$type, $rhFactor] = BatchPaperRequestRules::split($group) ?? ['', ''];

        return $this->stock($facilityId)->where('type', $type)->where('rh_factor', $rhFactor);
    }

    /**
     * One page of the list, the unit that expires first leading (the one a facility should reach for first).
     *
     * @param  Builder<BloodUnit>  $query  one of the lists above
     * @param  list<string>  $exclude  serial numbers already added
     * @param  int|null  $patientId  the patient of a request that is not made yet, whose failed crossmatches block a unit
     * @return array{cards: list<array<string, mixed>>, total: int}
     */
    public function page(Builder $query, string $search = '', int $offset = 0, array $exclude = [], ?string $requestId = null, ?int $patientId = null): array
    {
        $needle = trim(mb_substr($search, 0, 64));

        if ($needle !== '') {
            // "%" and "_" in what was typed are text, not wildcards.
            $query->where('serial_number', 'like', '%'.addcslashes($needle, '\\%_').'%');
        }

        if ($exclude !== []) {
            $query->whereNotIn('serial_number', array_map('strval', $exclude));
        }

        $total = (clone $query)->count();

        $units = $query->orderBy('expiration')->orderBy('serial_number')
            ->offset(max(0, $offset))
            ->limit($offset <= 0 ? self::FIRST_PAGE : self::PAGE)
            ->get();

        // R4.2.5: a unit that failed crossmatching with the request's patient can never be linked to any request of theirs
        // again. It stays in the list, blocked, with the reason, so staff see why it cannot be added.
        $patientId ??= $requestId === null ? null : BloodRequest::query()->whereKey($requestId)->value('patient_id');
        $failed = ($requestId === null && $patientId === null) || $units->isEmpty() ? [] : BloodUnitTimeline::query()
            ->when($patientId !== null, fn ($rows) => $rows->where('patient_id', $patientId), fn ($rows) => $rows->where('request_id', $requestId))
            ->where('action', BloodUnitAction::FailedCrossmatching)
            ->whereIn('blood_id', $units->modelKeys())
            ->pluck('blood_id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        return [
            'cards' => $units->map(fn (BloodUnit $unit): array => [
                ...UnitCard::of($unit),
                'blocked' => in_array((string) $unit->getKey(), $failed, true) ? 'Failed crossmatching with this patient' : null,
            ])->values()->all(),
            'total' => $total,
        ];
    }
}
