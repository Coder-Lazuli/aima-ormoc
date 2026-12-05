<?php

namespace App\Actions;

use App\Models\Contact;
use App\Models\User;
use App\Services\AuditService;

/**
 * R1.15 — a person accepts the Terms and Conditions.
 *
 * Shared by the web acceptance screen and the donor API, so both record it the same way: the flag, the verified
 * contacts switched on for notices, and one `TERMS_ACCEPTED` audit. Accepting is recorded once: a second call (a
 * double press, a retried request) finds the Terms already accepted and changes nothing.
 */
class AcceptTermsAction
{
    public function __construct(private readonly AuditService $audits) {}

    /**
     * @return bool true when this call recorded the acceptance, false when it had already been recorded
     */
    public function handle(User $user): bool
    {
        if ((bool) $user->termsconditions_consented) {
            return false;
        }

        $user->forceFill(['termsconditions_consented' => true])->save();

        Contact::query()
            ->where('claiming_user_id', $user->getKey())
            ->whereNotNull('verified_at')
            ->update(['notify' => true]);

        $this->audits->record(
            code: 'TERMS_ACCEPTED',
            subjectType: 'users',
            subjectId: $user->getKey(),
            description: 'Terms and Conditions accepted',
            actor: $user,
        );

        return true;
    }
}
