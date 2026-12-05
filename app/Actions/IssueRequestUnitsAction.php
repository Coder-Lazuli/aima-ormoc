<?php

namespace App\Actions;

use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BloodUnitCrossmatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.6, R5.2 (drafted, B162): the units of this facility's own request that are on site, issued together. It is
 * IssueBloodUnitAction for each unit, one after another in one transaction, so a refusal of any unit leaves every unit as it
 * was, and the request's version, as the page read it, is checked first.
 *
 * Each unit keeps the rules of one issue: held by this facility, stored, unexpired, on a slot that is on site. The emergency
 * skip is a staff assertion that applies only to the units with no passed crossmatch on file; the others are issued on theirs,
 * and each ISSUED entry says which it was.
 */
class IssueRequestUnitsAction
{
    public function __construct(
        private readonly IssueBloodUnitAction $issues,
        private readonly BloodUnitCrossmatch $crossmatch,
    ) {}

    /**
     * Every unit linked to a slot of the request that has not been issued yet, whoever holds it, in the order of the slots: the
     * ones that can leave now and the ones that cannot (refusal tells which).
     *
     * @return Collection<int, BloodUnit>
     */
    public function linked(BloodRequest $request): Collection
    {
        return BloodUnit::query()
            ->withoutGlobalScopes()
            ->with(['requestUnit', 'keptBy'])
            ->where('request_id', $request->getKey())
            ->whereHas('requestUnit', fn ($slots) => $slots->whereNotIn('status', [RequestUnitStatus::Issued->value, RequestUnitStatus::Cancelled->value]))
            ->get()
            ->sortBy(fn (BloodUnit $unit): int => (int) $unit->request_unit_id)
            ->values();
    }

    /** Why a linked unit cannot be issued by this facility now, or null when it can: the one rule behind the list and the issue. */
    public function refusal(BloodUnit $unit, BsfStaffAccount $actor): ?string
    {
        return match (true) {
            (int) $unit->kept_by_verified_bsf !== (int) $actor->bsf_verified_id => 'Held by another facility.',
            $unit->status !== BloodUnitStatus::Stored => 'Still in screening: it can be issued once it is stored.',
            $unit->expiration !== null && $unit->expiration->lte(now()) => 'Past its expiration.',
            $unit->requestUnit?->status !== RequestUnitStatus::OnSite => 'Not on site yet: its slot is '.mb_strtolower((string) $unit->requestUnit?->status->getLabel()).'.',
            default => null,
        };
    }

    /**
     * The units that can be issued for the request now: this facility's own, stored, not past their expiration, each on a
     * slot that is on site.
     *
     * @return Collection<int, BloodUnit>
     */
    public function eligible(BloodRequest $request, BsfStaffAccount $actor): Collection
    {
        return $this->linked($request)->filter(fn (BloodUnit $unit): bool => $this->refusal($unit, $actor) === null)->values();
    }

    /** Why nothing can be issued for the request now, or null when something can: the answer the page's disabled button gives. */
    public function whyNone(BloodRequest $request, BsfStaffAccount $actor): ?string
    {
        if (! $request->status->isOngoing()) {
            return 'This blood request is no longer open.';
        }

        return $this->eligible($request, $actor)->isEmpty() ? 'No unit of this request is on site and ready to be issued.' : null;
    }

    /** Whether a passed crossmatch is on file for the unit against this request. */
    public function crossmatched(BloodUnit $unit, BloodRequest $request): bool
    {
        return $this->crossmatch->hasPassed($unit, (string) $request->getKey());
    }

    /**
     * @param  list<string>  $serials  serial numbers of the units to issue
     * @return Collection<int, BloodUnit> the units issued
     */
    public function handle(BloodRequest $request, BsfStaffAccount $actor, array $serials, ?string $notes, bool $emergencyCrossmatchSkip, ?string $occurredAt, int $baseVersion): Collection
    {
        $serials = array_values(array_unique(array_map('strval', $serials)));

        if ($serials === []) {
            throw ValidationException::withMessages(['units' => 'Choose at least one unit to issue.']);
        }

        return DB::transaction(function () use ($request, $actor, $serials, $notes, $emergencyCrossmatchSkip, $occurredAt, $baseVersion): Collection {
            $locked = BloodRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $locked->from_verified_bsf_id !== (int) $actor->bsf_verified_id) {
                throw ValidationException::withMessages(['request' => 'Units are issued here for this facility\'s own requests only.']);
            }

            if ((int) $locked->version !== $baseVersion) {
                throw ValidationException::withMessages(['version' => 'This request was changed by someone else. Refresh and try again.']);
            }

            if (! $locked->status->isOngoing()) {
                throw ValidationException::withMessages(['request' => 'This blood request is no longer open.']);
            }

            $issued = collect();

            foreach ($serials as $serial) {
                $unit = BloodUnit::query()->withoutGlobalScopes()->whereKey($serial)->first();

                if ($unit === null || (string) $unit->request_id !== (string) $locked->getKey()) {
                    throw ValidationException::withMessages(['units' => 'Only units of this request can be issued for it.']);
                }

                // The skip is for a unit with no crossmatch to rely on: a unit with one is issued on it.
                $issued->push($this->issues->handle(
                    $unit,
                    $actor,
                    $notes,
                    emergencyCrossmatchSkip: $emergencyCrossmatchSkip && ! $this->crossmatched($unit, $locked),
                    occurredAt: $occurredAt,
                ));
            }

            return $issued;
        }, 3);
    }
}
