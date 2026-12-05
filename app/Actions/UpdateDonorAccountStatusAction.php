<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\DonorAccount;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\AuditService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateDonorAccountStatusAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
        private readonly AccountLinkService $links,
    ) {}

    /**
     * Change a donor account's active status, auditing the transition
     * (R2.1: DONOR_ACCOUNT_SUSPENDED / DEACTIVATED / REACTIVATED).
     *
     * Pass $baseVersion when the caller is propagating a client-supplied
     * version (OCC — self deactivation vs admin suspension). A mismatch means
     * the row was changed elsewhere since it was loaded, and the write fails.
     *
     * `$reason` is recorded with the audit entry when an admin gives one (R1.18). When the change is
     * made on someone's behalf (the Accounts pages), pass `$actor` and their `$actorRole`: an app
     * admin, or a blood bank administrator with authority over donors, then notifies the donor too.
     *
     * @throws ValidationException
     */
    public function handle(DonorAccount $account, DonorAccountStatus $status, ?int $baseVersion = null, ?string $reason = null, ?User $actor = null, ?string $actorRole = null): DonorAccount
    {
        return DB::transaction(function () use ($account, $status, $baseVersion, $reason, $actor, $actorRole): DonorAccount {
            $lockedAccount = $account->newQuery()->lockForUpdate()->findOrFail($account->getKey());
            $account->setRawAttributes($lockedAccount->getAttributes(), true)->unsetRelations();

            if ($baseVersion !== null && (int) $baseVersion !== (int) $account->version) {
                throw ValidationException::withMessages([
                    'active_status' => 'This record was modified by another user. Please refresh and try again.',
                ]);
            }

            $originalStatus = $this->statusValue($account->getOriginal('active_status'));

            $isSelfService = $actor !== null && $actor->id === $account->user_id && $actorRole === null;

            if ($isSelfService) {
                $expectedStatus = match ($status) {
                    DonorAccountStatus::Active => DonorAccountStatus::Deactivated,
                    DonorAccountStatus::Deactivated => DonorAccountStatus::Active,
                    DonorAccountStatus::Suspended => null,
                };

                if (
                    $actor->profile()->where('block_status', ProfileBlockStatus::Blocked)->exists()
                    || ($account->active_status !== $status && $account->active_status !== $expectedStatus)
                    || $expectedStatus === null
                ) {
                    throw ValidationException::withMessages([
                        'active_status' => 'Your donor access changed. Refresh the page and try again.',
                    ]);
                }
            }

            if ($originalStatus === $status->value) {
                return $account;
            }

            $account->update(['active_status' => $status->value]);
            $account->increment('version');

            if ($account->user !== null) {
                $this->links->revokeIfLockedOut($account->user);
            }

            $auditCode = $this->auditCode($status);

            $this->audits->record(
                code: $auditCode,
                subjectType: 'users',
                subjectId: $account->user_id,
                description: "Changed {$account->user?->name}'s donor account status from {$originalStatus} to {$status->value}",
                details: [
                    'donor_account_id' => $account->id,
                    'from' => $originalStatus,
                    'to' => $status->value,
                ] + (filled($reason) ? ['reason' => $reason] : []),
                actor: $actor,
                actorRole: $actorRole,
            );

            if (
                in_array($status, [DonorAccountStatus::Suspended, DonorAccountStatus::Active], true)
                && ! $isSelfService
                && $this->changedByAnAdministrator($actor, $account)
                && $account->user !== null
            ) {
                $this->notifications->create(
                    code: $auditCode,
                    payload: [
                        'donor_account_id' => $account->id,
                        'from' => $originalStatus,
                        'to' => $status->value,
                    ],
                    recipients: [new NotificationRecipient($account->user, AccountRole::Donor)],
                );
            }

            return $account;
        });
    }

    /**
     * Whether an administrator made the change, so the donor is told: the signed-in app admin, or
     * the actor given explicitly when they have authority over donors (a blood bank administrator).
     * Self-deactivation and any other change by an ordinary user tell nobody.
     */
    private function changedByAnAdministrator(?User $actor, DonorAccount $account): bool
    {
        $isActiveAppAdmin = fn (?User $user): bool => $user?->appAdminAccount()->where('suspended', false)->exists() === true;

        if ($actor !== null && $account->user !== null) {
            return $isActiveAppAdmin($actor) || app(ManageableAccounts::class)->canManageDonorAccess($actor, $account->user);
        }

        return $isActiveAppAdmin(auth()->user());
    }

    private function auditCode(DonorAccountStatus $status): string
    {
        return match ($status) {
            DonorAccountStatus::Active => 'DONOR_ACCOUNT_REACTIVATED',
            DonorAccountStatus::Deactivated => 'DONOR_ACCOUNT_DEACTIVATED',
            DonorAccountStatus::Suspended => 'DONOR_ACCOUNT_SUSPENDED',
        };
    }

    private function statusValue(mixed $status): string
    {
        return $status instanceof \UnitEnum ? $status->value : (string) $status;
    }
}
