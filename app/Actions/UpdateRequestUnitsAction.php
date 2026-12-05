<?php

namespace App\Actions;

use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10, R5.2 (drafted, B149): the one change Manage units makes to this facility's own request, as a set: some of its own
 * units taken off the request, some added to its open slots. Both happen in one transaction, so a refusal of either leaves the
 * request as it was, and the request's version, as the page read it, is checked first.
 *
 * The additions and the removals are the existing actions' (LinkUnitsToRequestAction, ReleaseLinkedUnitAction), with their
 * rules: a unit goes to the first open slot of its component, and only a unit whose slot has not moved past the facility's
 * own steps (screening, ready or on site) can be released. A reason is required for the removals. The removals go first, so
 * the slots they free can take the units added.
 *
 * A unit another facility sent for the request is declined, not released (DeclineRequestUnitAction): the slot reopens and the
 * facility holding the unit is told why. That is allowed only while the slot awaits screening or is ready for pickup, and
 * only to an administrator; a unit past that is received or turned down on Inbound batches.
 */
class UpdateRequestUnitsAction
{
    public function __construct(
        private readonly LinkUnitsToRequestAction $links,
        private readonly ReleaseLinkedUnitAction $releases,
        private readonly DeclineRequestUnitAction $declines,
    ) {}

    /**
     * @param  list<string>  $add  serial numbers to add
     * @param  list<string>  $remove  serial numbers of units on the request to take off
     * @return array{added: Collection<int, BloodUnit>, released: Collection<int, BloodUnit>, declined: Collection<int, BloodUnit>, refused: array<string, string>}
     */
    public function handle(BloodRequest $request, BsfStaffAccount $actor, array $add, array $remove, ?string $reason, ?string $notes, int $baseVersion): array
    {
        $add = array_values(array_unique(array_map('strval', $add)));
        $remove = array_values(array_unique(array_map('strval', $remove)));
        $reason = $reason === null ? null : trim($reason);

        if ($add === [] && $remove === []) {
            throw ValidationException::withMessages(['units' => 'Nothing was changed: add or take off a unit first.']);
        }

        if ($remove !== [] && ($reason === null || $reason === '')) {
            throw ValidationException::withMessages(['reason' => 'Say why the units are being taken off the request.']);
        }

        return DB::transaction(function () use ($request, $actor, $add, $remove, $reason, $notes, $baseVersion): array {
            $locked = BloodRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $locked->from_verified_bsf_id !== (int) $actor->bsf_verified_id) {
                throw ValidationException::withMessages(['request' => 'Units are managed here on this facility\'s own requests only.']);
            }

            if ((int) $locked->version !== $baseVersion) {
                throw ValidationException::withMessages(['version' => 'This request was changed by someone else. Refresh and try again.']);
            }

            if (! $locked->status->isOngoing()) {
                throw ValidationException::withMessages(['request' => 'This blood request is no longer open.']);
            }

            $released = collect();
            $declined = collect();

            foreach ($remove as $serial) {
                $unit = BloodUnit::query()->whereKey($serial)->first();

                // A unit that is not on this request is not found.
                if ($unit === null || $unit->requestUnit?->blood_request_id !== $locked->getKey()) {
                    throw ValidationException::withMessages(['units' => 'Only units on this request can be taken off it.']);
                }

                // A unit this facility holds is released; one another facility sent is declined, which that facility is told.
                if ((int) $unit->kept_by_verified_bsf === (int) $actor->bsf_verified_id) {
                    $released->push($this->releases->handle($unit, (string) $reason, $actor));
                } else {
                    $this->declines->handle($unit->requestUnit, (string) $reason, $actor);
                    $declined->push($unit->refresh());
                }
            }

            $added = collect();
            $refused = [];

            if ($add !== []) {
                $result = $this->links->handle($actor, $locked->refresh(), $add, null, $notes);

                $added = $result['linked'];
                $refused = $result['refused'];
            }

            return ['added' => $added, 'released' => $released, 'declined' => $declined, 'refused' => $refused];
        }, 3);
    }
}
