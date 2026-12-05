<?php

namespace App\Actions;

use App\Enums\BloodUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\IssuanceReturnWindow;
use App\Support\ShortCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.6, R5.2 (drafted, B165): the units of this facility's own request that were issued, handed back unopened together. It is
 * RecordReturnedUnopenedAction for each unit, one after another in one transaction, so a refusal of any unit leaves every unit
 * as it was, and the request's version, as the page read it, is checked first.
 *
 * One time is stated for the whole record, so it must fall inside every unit's window and before its expiration: a refusal names the
 * unit and says why. A unit whose window has lapsed is recorded as the correction RecordReturnedUnopenedAction makes of it.
 */
class ReturnRequestUnitsAction
{
    public function __construct(
        private readonly RecordReturnedUnopenedAction $returns,
        private readonly IssuanceReturnWindow $window,
    ) {}

    /**
     * The units of the request this facility issued and has not had back: still issued, or lapsed, in the order of the slots.
     *
     * @return Collection<int, BloodUnit>
     */
    public function issued(BloodRequest $request, BsfStaffAccount $actor): Collection
    {
        return BloodUnit::query()
            ->withoutGlobalScopes()
            ->with(['requestUnit', 'keptBy'])
            ->where('request_id', $request->getKey())
            ->where('kept_by_verified_bsf', $actor->bsf_verified_id)
            ->whereIn('status', [BloodUnitStatus::Issued->value, BloodUnitStatus::IssuedUnreturned->value])
            ->get()
            ->sortBy(fn (BloodUnit $unit): int => (int) $unit->request_unit_id)
            ->values();
    }

    /** The last moment a return can be stated for the unit: the end of its window or its expiration, whichever is first. */
    public function returnableUntil(BloodUnit $unit): ?Carbon
    {
        $ends = $this->window->issuedAt($unit)?->copy()->addMinutes(IssuanceReturnWindow::MINUTES);

        if ($ends === null || ($unit->expiration !== null && $unit->expiration->lt($ends))) {
            return $unit->expiration?->copy() ?? $ends;
        }

        return $ends;
    }

    /**
     * @param  list<string>  $serials  serial numbers of the units handed back
     * @return Collection<int, BloodUnit> the units, as they are after the return: a unit that came back before it expired and is recorded after goes on to To discard
     */
    public function handle(BloodRequest $request, BsfStaffAccount $actor, array $serials, ?string $notes, ?string $occurredAt, int $baseVersion): Collection
    {
        $serials = array_values(array_unique(array_map('strval', $serials)));

        if ($serials === []) {
            throw ValidationException::withMessages(['units' => 'Choose at least one unit to return.']);
        }

        return DB::transaction(function () use ($request, $actor, $serials, $notes, $occurredAt, $baseVersion): Collection {
            $locked = BloodRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $locked->from_verified_bsf_id !== (int) $actor->bsf_verified_id) {
                throw ValidationException::withMessages(['request' => 'Units are returned here for this facility\'s own requests only.']);
            }

            if ((int) $locked->version !== $baseVersion) {
                throw ValidationException::withMessages(['version' => 'This request was changed by someone else. Refresh and try again.']);
            }

            $when = $occurredAt === null ? null : Carbon::parse($occurredAt);
            $returned = collect();

            foreach ($serials as $serial) {
                $unit = BloodUnit::query()->withoutGlobalScopes()->whereKey($serial)->first();

                if ($unit === null || (string) $unit->request_id !== (string) $locked->getKey()) {
                    throw ValidationException::withMessages(['units' => 'Only units of this request can be returned for it.']);
                }

                try {
                    $returned->push($this->returns->handle($unit, $actor, $when, $notes));
                } catch (ValidationException $exception) {
                    // Which unit refused is as much of the answer as why, when several are handed back.
                    throw ValidationException::withMessages([
                        'units' => 'Unit '.ShortCode::of((string) $unit->getKey()).': '.collect($exception->errors())->flatten()->implode(' '),
                    ]);
                }
            }

            return $returned;
        }, 3);
    }
}
