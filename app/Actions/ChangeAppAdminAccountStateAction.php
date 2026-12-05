<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Models\AppAdminAccount;
use App\Models\User;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\AuditService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * R1.18 / R3.5: suspend or reactivate one app admin account. Authorized through
 * AppAdminAccountPolicy: never your own, and never the last active one. Only
 * this access changes; the person's other accesses are untouched.
 */
class ChangeAppAdminAccountStateAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
        private readonly AccountLinkService $links,
    ) {}

    public function suspend(AppAdminAccount $account, User $actor, ?string $reason = null): void
    {
        $this->change($account, $actor, 'suspend', function (AppAdminAccount $locked) use ($actor, $reason): void {
            $locked->update(['suspended' => true]);
            $this->links->revokeIfLockedOut($locked->user);

            $this->record('APP_ADMIN_ACCOUNT_SUSPENDED', "Suspended {$locked->user?->name}'s app admin account", $locked, $actor, ['from' => 'ACTIVE', 'to' => 'SUSPENDED'], $reason);
        });
    }

    public function reactivate(AppAdminAccount $account, User $actor, ?string $reason = null): void
    {
        $this->change($account, $actor, 'reactivate', function (AppAdminAccount $locked) use ($actor, $reason): void {
            $locked->update(['suspended' => false]);

            $this->record('APP_ADMIN_ACCOUNT_REACTIVATED', "Reactivated {$locked->user?->name}'s app admin account", $locked, $actor, ['from' => 'SUSPENDED', 'to' => 'ACTIVE'], $reason);
        });
    }

    private function change(AppAdminAccount $account, User $actor, string $ability, callable $apply): void
    {
        DB::transaction(function () use ($account, $actor, $ability, $apply): void {
            // Locking every admin row makes "is this the last active one" a decision taken
            // one change at a time.
            AppAdminAccount::query()->lockForUpdate()->get();

            $locked = AppAdminAccount::query()->findOrFail($account->getKey());
            $actor->unsetRelation('appAdminAccount');

            Gate::forUser($actor)->authorize($ability, $locked);

            $apply($locked);
        });
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(string $code, string $description, AppAdminAccount $account, User $actor, array $details, ?string $reason): void
    {
        $details = ['app_admin_account_id' => $account->id, ...$details];

        $this->audits->record(
            code: $code,
            subjectType: 'users',
            subjectId: (int) $account->user_id,
            description: $description,
            details: $details + ($reason !== null && $reason !== '' ? ['reason' => $reason] : []),
            actor: $actor,
            actorRole: AccountRole::AppAdministrator->value,
        );

        $this->notifications->create(
            code: $code,
            payload: $details,
            recipients: [new NotificationRecipient($account->user, AccountRole::AppAdministrator)],
        );
    }
}
