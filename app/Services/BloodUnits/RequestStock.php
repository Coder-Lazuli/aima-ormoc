<?php

namespace App\Services\BloodUnits;

use App\Enums\BloodComponent;
use App\Enums\BloodUnitAction;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Services\BloodRequests\RequestShape;
use Illuminate\Database\Eloquent\Builder;

/**
 * R5.1 (drafted, B186): the stock of a facility that could fill the open slots of a request, and the rule that follows from it: a request
 * is not published while the facility holds such a unit, since it would be asking the network for what it has on its own shelf.
 *
 * A unit counts when it is in the stock count's own sense (held by the facility, stored, not set aside, not expired), exactly the
 * request's blood type and Rh, of a component with a slot still open, and it has not failed crossmatching against the patient.
 * One such unit is enough to refuse, whatever the slots still open.
 */
class RequestStock
{
    public function __construct(private readonly ReservableUnitFinder $finder) {}

    /**
     * The units that could fill a slot of the shape.
     *
     * @param  list<string>  $except  serial numbers to leave out (units already chosen for the request)
     * @return Builder<BloodUnit>
     */
    public function matching(RequestShape $shape, array $except = []): Builder
    {
        $units = $this->finder->forRequest($shape->facilityId, $shape->type, $shape->rhFactor, $shape->components())
            ->when($except !== [], fn (Builder $query): Builder => $query->whereNotIn('serial_number', $except));

        if ($shape->patientId === null && $shape->requestId === null) {
            return $units;
        }

        return $units->whereNotIn('serial_number', BloodUnitTimeline::query()
            ->where('action', BloodUnitAction::FailedCrossmatching)
            ->when(
                $shape->patientId !== null,
                fn (Builder $rows): Builder => $rows->where('patient_id', $shape->patientId),
                fn (Builder $rows): Builder => $rows->where('request_id', $shape->requestId),
            )
            ->select('blood_id'));
    }

    /** Why a request that exists cannot be published for want of linking its own stock first, or null when it can. */
    public function publishRefusal(BloodRequest $request): ?string
    {
        return $this->refusalFor(RequestShape::fromRequest($request));
    }

    /**
     * The same, for a request that is not made yet, with the units already chosen for it counted as filling their slots.
     *
     * @param  list<string>  $chosen  serial numbers of the units chosen for the request
     */
    public function publishRefusalFor(RequestShape $shape, array $chosen = []): ?string
    {
        $taken = BloodUnit::query()->whereIn('serial_number', $chosen)->get()
            ->countBy(fn (BloodUnit $unit): string => (string) $unit->component)
            ->all();

        return $this->refusalFor($shape->without($taken), $chosen);
    }

    /** @param  list<string>  $except */
    private function refusalFor(RequestShape $shape, array $except = []): ?string
    {
        if ($shape->components() === []) {
            return null;
        }

        $standing = $this->matching($shape, $except)->get()->countBy(fn (BloodUnit $unit): string => (string) $unit->component);

        if ($standing->isEmpty()) {
            return null;
        }

        $parts = $standing->map(fn (int $count, string $component): string => $count.' '.(BloodComponent::tryFrom($component)?->getLabel() ?? $component))->values()->implode(', ');
        $total = $standing->sum();

        return sprintf(
            '%d matching %s in stock (%s). Link %s to this request before publishing it.',
            $total,
            $total === 1 ? 'unit is' : 'units are',
            $parts,
            $total === 1 ? 'it' : 'them',
        );
    }
}
