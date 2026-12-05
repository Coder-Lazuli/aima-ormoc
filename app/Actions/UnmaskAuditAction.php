<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\UnmaskRequest;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnmaskAuditAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Open a 15-minute unmasked window on an audit event and notify every app
     * administrator (read-only awareness). The request row is immutable.
     *
     * @throws ValidationException
     */
    public function handle(Audit $audit, string $justification): UnmaskRequest
    {
        $admin = auth()->user();

        if ($admin === null || $admin->appAdminAccount === null) {
            throw ValidationException::withMessages([
                'justification' => 'Only an app administrator can unmask an audit event.',
            ]);
        }

        $justification = trim($justification);

        if ($justification === '') {
            throw ValidationException::withMessages([
                'justification' => 'A justification is required to unmask this audit event.',
            ]);
        }

        return DB::transaction(function () use ($audit, $admin, $justification): UnmaskRequest {
            $requestedAt = now();

            $unmask = UnmaskRequest::create([
                'audit_id' => $audit->id,
                'requested_by' => $admin->appAdminAccount->id,
                'justification' => $justification,
                'requested_at' => $requestedAt,
                'expires_at' => $requestedAt->copy()->addMinutes(15),
            ]);

            $this->audits->record(
                code: 'AUDIT_UNMASKED',
                subjectType: $audit->subject_type,
                subjectId: $audit->subject_id,
                description: 'An audit event was unmasked',
                details: [
                    'audit_id' => $unmask->audit_id,
                    'justification' => $justification,
                ],
                actor: $admin,
                actorRole: AccountRole::AppAdministrator->value,
            );

            $this->notifyPeerAdministrators($unmask, $admin);

            return $unmask;
        });
    }

    private function notifyPeerAdministrators(UnmaskRequest $unmask, User $requester): void
    {
        $recipients = AppAdminAccount::query()
            ->with('user')
            ->where('user_id', '!=', $requester->id)
            ->get()
            ->map(fn (AppAdminAccount $account): ?NotificationRecipient => $account->user === null
                ? null
                : new NotificationRecipient($account->user, AccountRole::AppAdministrator))
            ->filter()
            ->values();

        $this->notifications->create(
            code: 'UNMASK_REQUESTED',
            payload: [
                'audit_id' => $unmask->audit_id,
                'requested_by' => $requester->id,
                'requested_at' => $unmask->requested_at->toIso8601String(),
                'expires_at' => $unmask->expires_at->toIso8601String(),
            ],
            recipients: $recipients,
        );
    }
}
