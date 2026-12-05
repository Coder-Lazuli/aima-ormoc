<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Enums\BsfStatus;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\AuditService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use App\Support\ActorRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * R1.18 / R3.3: suspend, reactivate or change the role of one BSF staff account.
 *
 * Authorized through BsfStaffAccountPolicy (an active app admin, or an
 * administrator of the same facility; never on their own account). Only this one access changes: nothing cascades
 * to the person's other accesses (R3.5).
 */
class ChangeBsfStaffAccountStateAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
        private readonly AccountLinkService $links,
    ) {}

    public function suspend(BsfStaffAccount $account, User $actor, ?string $reason = null): void
    {
        $this->change($account, $actor, 'suspend', function (BsfStaffAccount $locked) use ($actor, $reason): void {
            $locked->update(['suspended' => true]);
            $this->links->revokeIfLockedOut($locked->user);

            $this->record('BSF_STAFF_ACCOUNT_SUSPENDED', "Suspended {$locked->user?->name}'s staff account", $locked, $actor, ['from' => 'ACTIVE', 'to' => 'SUSPENDED'], $reason);
        });
    }

    public function reactivate(BsfStaffAccount $account, User $actor, ?string $reason = null): void
    {
        $this->change($account, $actor, 'reactivate', function (BsfStaffAccount $locked) use ($actor, $reason): void {
            $locked->update(['suspended' => false]);

            $this->record('BSF_STAFF_ACCOUNT_REACTIVATED', "Reactivated {$locked->user?->name}'s staff account", $locked, $actor, ['from' => 'SUSPENDED', 'to' => 'ACTIVE'], $reason);
        });
    }

    public function changeRole(BsfStaffAccount $account, string $newRole, User $actor): void
    {
        $this->change($account, $actor, 'changeRole', function (BsfStaffAccount $locked) use ($newRole, $actor): void {
            if ($newRole === $locked->role) {
                return;
            }

            $from = $locked->role;
            $locked->update(['role' => $newRole]);

            $this->record('BSF_STAFF_ROLE_CHANGED', "Changed {$locked->user?->name}'s staff role from {$from} to {$newRole}", $locked, $actor, ['from' => $from, 'to' => $newRole]);
        });
    }

    /**
     * Move the staff access to another active facility (R1.18). The role stays as it is.
     */
    public function changeFacility(BsfStaffAccount $account, int $newFacilityId, User $actor): void
    {
        DB::transaction(function () use ($account, $newFacilityId, $actor): void {
            // Both facilities are locked, in id order, so concurrent moves are decided one at a time.
            $ids = collect([$account->bsf_verified_id, $newFacilityId])->unique()->sort()->values();
            $facilities = BsfVerified::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $locked = BsfStaffAccount::query()->lockForUpdate()->findOrFail($account->getKey());
            $actor->unsetRelation('appAdminAccount')->unsetRelation('bsfStaffAccount');

            Gate::forUser($actor)->authorize('changeFacility', $locked);

            if ((int) $locked->bsf_verified_id === $newFacilityId) {
                return;
            }

            $target = $facilities->get($newFacilityId);

            if ($target === null || $target->status !== BsfStatus::Active) {
                throw ValidationException::withMessages(['bsf_verified_id' => 'Choose an active verified facility.']);
            }

            $from = $facilities->get((int) $locked->bsf_verified_id);
            $locked->update(['bsf_verified_id' => $newFacilityId]);

            $this->record(
                'BSF_STAFF_FACILITY_CHANGED',
                "Moved {$locked->user?->name}'s staff access from {$from?->display_name} to {$target->display_name}",
                $locked,
                $actor,
                ['from_facility_id' => (int) $from?->id, 'to_facility_id' => $newFacilityId, 'from' => $from?->display_name, 'to' => $target->display_name],
            );
        });
    }

    /**
     * Lock the facility and the account so concurrent changes are decided one at a
     * time, then authorize against the locked state and apply the change.
     */
    private function change(BsfStaffAccount $account, User $actor, string $ability, callable $apply): void
    {
        DB::transaction(function () use ($account, $actor, $ability, $apply): void {
            BsfVerified::query()->lockForUpdate()->findOrFail($account->bsf_verified_id);

            $locked = BsfStaffAccount::query()->lockForUpdate()->findOrFail($account->getKey());
            $actor->unsetRelation('appAdminAccount')->unsetRelation('bsfStaffAccount');

            Gate::forUser($actor)->authorize($ability, $locked);

            $apply($locked);
        });
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(string $code, string $description, BsfStaffAccount $account, User $actor, array $details, ?string $reason = null): void
    {
        $details = ['bsf_staff_account_id' => $account->id, ...$details];

        $this->audits->record(
            code: $code,
            subjectType: 'users',
            subjectId: $account->user_id,
            description: $description,
            details: $details + ($reason !== null && $reason !== '' ? ['reason' => $reason] : []),
            actor: $actor,
            actorRole: $this->actorRole($actor),
        );

        $this->notifications->create(
            code: $code,
            payload: $details,
            recipients: [new NotificationRecipient($account->user, ActorRole::forFacilityStaff($account))],
        );
    }

    private function actorRole(User $actor): string
    {
        return $actor->appAdminAccount?->suspended === false
            ? AccountRole::AppAdministrator->value
            : ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value;
    }
}
