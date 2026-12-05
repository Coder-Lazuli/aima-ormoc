<?php

namespace App\Actions;

use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\BloodUnits\BatchMembership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.2.10 (drafted, B149): the one change Manage units makes to an open batch, as a set: some units added, some taken out. Both
 * happen in one transaction, so a refusal of either leaves the batch as it was. The batch's version, as the page read it,
 * is checked first, so two people changing one batch do not overwrite each other.
 *
 * The additions and the removals are the existing actions' (AddUnitsToBatchAction or LinkUnitsToRequestAction, and
 * ReleaseUnitsFromBatchAction), with their rules and notices: a reason is required for the removals, and the facility the
 * batch is for is told once of the additions and once of the withdrawals. A paper request's batch is never added to.
 *
 * The removals go first when the batch keeps a unit (so a request's slot they free can take an added one), and last when they
 * would empty it (so it is not cancelled before the additions arrive).
 */
class UpdateBatchUnitsAction
{
    public function __construct(
        private readonly BatchMembership $batches,
        private readonly AddUnitsToBatchAction $adds,
        private readonly LinkUnitsToRequestAction $links,
        private readonly ReleaseUnitsFromBatchAction $releases,
    ) {}

    /**
     * @param  list<string>  $add  serial numbers to add
     * @param  list<string>  $remove  serial numbers of units of the batch to take out
     * @return array{added: Collection<int, BloodUnit>, released: Collection<int, BloodUnit>, refused: array<string, string>}
     */
    public function handle(BloodBatch $batch, BsfStaffAccount $actor, array $add, array $remove, ?string $reason, ?string $notes, int $baseVersion): array
    {
        $add = array_values(array_unique(array_map('strval', $add)));
        $remove = array_values(array_unique(array_map('strval', $remove)));
        $reason = $reason === null ? null : trim($reason);

        if ($add === [] && $remove === []) {
            throw ValidationException::withMessages(['units' => 'Nothing was changed: add or take out a unit first.']);
        }

        if ($remove !== [] && ($reason === null || $reason === '')) {
            throw ValidationException::withMessages(['reason' => 'Say why the units are being taken out.']);
        }

        return DB::transaction(function () use ($batch, $actor, $add, $remove, $reason, $notes, $baseVersion): array {
            // The batch as the page read it: still the sender's, still open, not changed by anyone else since.
            $locked = $this->batches->lockedOwn($batch, $actor, [BloodBatchStatus::Open], $baseVersion);
            $request = $locked->target_kind === BloodBatchTarget::Request ? $locked->request : null;

            if ($add !== [] && $request?->from_unverified_bsf_id !== null) {
                throw ValidationException::withMessages(['units' => 'A paper request\'s batch cannot be added to: take units out of it, or make another.']);
            }

            $keeps = $locked->units()->count() - count($remove) > 0;
            $released = collect();
            $added = collect();
            $refused = [];

            $release = function () use (&$released, $locked, $actor, $remove, $reason): void {
                if ($remove !== []) {
                    $released = $this->releases->handle($locked->refresh(), $remove, $actor, (string) $reason);
                }
            };

            $addUnits = function () use (&$added, &$refused, $locked, $actor, $add, $request, $notes): void {
                if ($add === []) {
                    return;
                }

                $locked->refresh();
                // The request as the removals left it: taking units off a full request reopens it.
                $request?->refresh();

                $result = $request === null
                    ? $this->adds->handle($actor, (int) $locked->destination_bsf_id, $add, $locked, $notes)
                    : $this->links->handle($actor, $request, $add, $locked, $notes);

                $added = $result['added'] ?? $result['linked'];
                $refused = $result['refused'];
            };

            if ($keeps) {
                $release();
                $addUnits();
            } else {
                $addUnits();
                $release();
            }

            return ['added' => $added, 'released' => $released, 'refused' => $refused];
        }, 3);
    }
}
