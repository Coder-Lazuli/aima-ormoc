<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;

/**
 * R1.8 — what is recorded when a person's password changes: the `PASSWORD_CHANGED` audit with how it came about, and,
 * unless it was the first password set at the first sign-in, a security notice to the person's contacts.
 *
 * Shared by the web account page, which lets Filament save the password, and the donor API, so the two record it alike.
 */
class RecordPasswordChangedAction
{
    public const FORCED_FIRST_LOGIN = 'forced_first_login';

    public const VOLUNTARY = 'voluntary';

    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
    ) {}

    public function handle(User $user, string $trigger): void
    {
        $this->audits->record(
            code: 'PASSWORD_CHANGED',
            subjectType: 'users',
            subjectId: $user->id,
            description: 'Password changed',
            details: ['trigger' => $trigger],
            actor: $user,
        );

        // The first password a person sets at their first sign-in is not news to them; a change they make later is
        // one their other contacts should hear about.
        if ($trigger === self::FORCED_FIRST_LOGIN) {
            return;
        }

        $this->notifications->create(
            code: 'PASSWORD_CHANGED',
            payload: ['trigger' => $trigger],
            recipients: [new NotificationRecipient($user, AccountRole::All)],
        );
    }
}
