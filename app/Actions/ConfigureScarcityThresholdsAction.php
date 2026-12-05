<?php

namespace App\Actions;

use App\Enums\BsfStaffRole;
use App\Models\BsfScarcityThreshold;
use App\Models\BsfStaffAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R5.4 / R8.1 — set the threshold on one or many of a facility's combinations.
 *
 * The configuration list groups combinations that share a value, so one change
 * from an administrator usually covers several rows; they are written together
 * in one transaction or not at all. Only `threshold` is writable here: the
 * facility-wide public-count flag and the per-component public alerts live in
 * {@see ConfigureScarcitySettingsAction}.
 *
 * The rows themselves were provisioned at verification (R3.1), so this never
 * creates one. ADMINISTRATOR-only (R5.4-TAC3). No audit entry: R5.4 states this
 * is a computed display setting, not an identity or security event.
 */
class ConfigureScarcityThresholdsAction
{
    /**
     * @param  iterable<BsfScarcityThreshold>  $thresholds
     * @return int number of rows written
     *
     * @throws AuthorizationException when the actor is not an active ADMINISTRATOR of the rows' facility
     * @throws ValidationException on a negative threshold
     */
    public function handle(iterable $thresholds, int|string $threshold, BsfStaffAccount $actor): int
    {
        $rows = collect($thresholds)->values();

        $this->authorize($rows->all(), $actor);

        // R5.4-TAC2: threshold >= 0 is the guard that makes the "a stockout can
        // never be suppressed" rule true. A negative threshold would let a
        // facility sit above its own zero and hide it.
        $validated = Validator::make(
            ['threshold' => $threshold],
            ['threshold' => ['required', 'integer', 'min:0']],
        )->validate();

        if ($rows->isEmpty()) {
            return 0;
        }

        return DB::transaction(fn (): int => BsfScarcityThreshold::query()
            ->whereKey($rows->map->getKey()->all())
            ->where('bsf_verified_id', $actor->bsf_verified_id)
            ->lockForUpdate()
            ->update([
                'threshold' => (int) $validated['threshold'],
                // The first real configuration stamps the author; a provisioned
                // row has none, because a facility has no staff accounts at
                // verification time (see ProvisionScarcityThresholdsAction).
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
            ]));
    }

    /**
     * @param  list<BsfScarcityThreshold>  $rows
     */
    private function authorize(array $rows, BsfStaffAccount $actor): void
    {
        $actor->loadMissing('bsfVerified');

        $foreign = collect($rows)->contains(
            fn (BsfScarcityThreshold $row): bool => (int) $row->bsf_verified_id !== (int) $actor->bsf_verified_id,
        );

        if (
            ! $actor->isActive()
            || $actor->role !== BsfStaffRole::Administrator->value
            || $foreign
        ) {
            throw new AuthorizationException(
                'Only an administrator of this facility can configure its scarcity thresholds.'
            );
        }
    }
}
