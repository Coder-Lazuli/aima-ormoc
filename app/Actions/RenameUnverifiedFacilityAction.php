<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Enums\BsfStatus;
use App\Exceptions\SimilarFacilityExists;
use App\Models\BloodServiceFacility;
use App\Models\BsfStaffAccount;
use App\Models\BsfUnverified;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Facilities\FacilityNameMatcher;
use App\Services\Facilities\UnverifiedFacilityReferences;
use App\Support\ActorRole;
use App\Support\FacilityNameKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R3.2 — correcting an unverified facility's name.
 *
 * Two people may. Staff of the facility that registered it may fix its name
 * while no other verified facility's records refer to it; there is no time
 * limit, since the reference rule is what tracks harm. An app administrator
 * may always, which is how disputes and mistakes the staff can no longer reach
 * are resolved. Nobody deletes a placeholder.
 *
 * The name is stored once on the shared facility row. A placeholder's full and
 * display names are one string, so both change together, and the same
 * uniqueness and look-alike rules as creating it apply (excluding itself).
 * Every rename is audited with the old and new name.
 */
class RenameUnverifiedFacilityAction
{
    public function __construct(
        private readonly FacilityNameMatcher $matcher,
        private readonly UnverifiedFacilityReferences $references,
        private readonly AuditService $audit,
    ) {}

    /**
     * Whether staff of this facility may rename it right now, and if not, why.
     * The page uses the same answer to show or hide the control.
     */
    public function staffBlockedReason(BsfUnverified $unverified, BsfStaffAccount $actor): ?string
    {
        $actor->loadMissing('bsfVerified');

        if ($unverified->isPromoted()) {
            return 'This facility is verified now. Its name is corrected from the verified facility record.';
        }

        if (! $actor->isActive() || $actor->bsfVerified?->status !== BsfStatus::Active) {
            return 'Only active staff can correct a facility name.';
        }

        if ($unverified->created_by_bsf_verified_id === null
            || (int) $unverified->created_by_bsf_verified_id !== (int) $actor->bsf_verified_id) {
            return 'Only the facility that registered it can correct this name. Ask an app administrator.';
        }

        if ($this->references->referencedByOtherFacilities($unverified)) {
            return 'Another facility already refers to this facility, so only an app administrator can correct it.';
        }

        return null;
    }

    /**
     * @throws AuthorizationException when the staff member may not rename it now
     * @throws SimilarFacilityExists when the new name looks like another facility and was not confirmed
     * @throws ValidationException on an empty or duplicate name
     */
    public function asStaff(BsfUnverified $unverified, string $name, BsfStaffAccount $actor, bool $confirmedDistinct = false): BsfUnverified
    {
        $reason = $this->staffBlockedReason($unverified, $actor);

        if ($reason !== null) {
            throw new AuthorizationException($reason);
        }

        $actor->loadMissing('user');

        return $this->rename(
            $unverified,
            $name,
            $confirmedDistinct,
            $actor->user,
            ActorRole::forFacilityStaff($actor)->value,
            // Re-checked inside the lock, so a reference recorded in between wins.
            fn (BsfUnverified $locked): ?string => $this->staffBlockedReason($locked, $actor),
        );
    }

    /**
     * @throws AuthorizationException when the user is not an active app administrator
     * @throws SimilarFacilityExists
     * @throws ValidationException
     */
    public function asAppAdministrator(BsfUnverified $unverified, string $name, User $admin, bool $confirmedDistinct = false): BsfUnverified
    {
        $account = $admin->appAdminAccount;

        if ($account === null || $account->suspended) {
            throw new AuthorizationException('Only an app administrator can correct this facility.');
        }

        if ($unverified->isPromoted()) {
            throw new AuthorizationException('This facility is verified now. Edit it from the verified facilities.');
        }

        return $this->rename($unverified, $name, $confirmedDistinct, $admin, AccountRole::AppAdministrator->value, null);
    }

    /**
     * @param  (callable(BsfUnverified): ?string)|null  $recheck  returns a refusal reason, evaluated under the lock
     */
    private function rename(
        BsfUnverified $unverified,
        string $name,
        bool $confirmedDistinct,
        User $actor,
        string $actorRole,
        ?callable $recheck,
    ): BsfUnverified {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
        $key = FacilityNameKey::for($name);

        if ($name === '' || mb_strlen($name) > 255 || $key === '') {
            throw ValidationException::withMessages(['full_name' => 'Enter the facility name.']);
        }

        $facilityId = $unverified->bsf_id;

        $taken = BloodServiceFacility::query()
            ->whereKeyNot($facilityId)
            ->where(fn ($query) => $query->where('name_key', $key)->orWhere('full_name_key', $key))
            ->first();

        if ($taken !== null) {
            throw ValidationException::withMessages([
                'full_name' => "A facility named \"{$taken->display_name}\" already exists.",
            ]);
        }

        $similar = $this->matcher->likelyDuplicates($name)->reject(fn (array $m): bool => $m['id'] === (int) $facilityId)->values();

        if ($similar->isNotEmpty() && ! $confirmedDistinct) {
            throw SimilarFacilityExists::forMatches($similar);
        }

        return DB::transaction(function () use ($unverified, $name, $actor, $actorRole, $recheck): BsfUnverified {
            $facility = BloodServiceFacility::query()->whereKey($unverified->bsf_id)->lockForUpdate()->firstOrFail();
            $fresh = $unverified->fresh() ?? $unverified;

            if ($recheck !== null && ($reason = $recheck($fresh)) !== null) {
                throw new AuthorizationException($reason);
            }

            $old = (string) $facility->display_name;

            if ($old === $name && (string) $facility->full_name === $name) {
                return $fresh;
            }

            $changes = [];

            if ((string) $facility->full_name !== $name) {
                $changes['full_name'] = [$facility->full_name, $name];
            }

            if ($old !== $name) {
                $changes['display_name'] = [$old, $name];
            }

            $facility->forceFill([
                'full_name' => $name,
                'display_name' => $name,
                'version' => (int) $facility->version + 1,
            ])->save();

            $this->audit->record(
                code: 'FACILITY_UPDATED',
                subjectType: 'blood_service_facilities',
                subjectId: (int) $facility->getKey(),
                description: "Corrected unverified BSF name from {$old} to {$name}",
                details: ['changes' => $changes, 'verified' => false],
                actor: $actor,
                actorRole: $actorRole,
            );

            return $fresh->refresh();
        });
    }
}
