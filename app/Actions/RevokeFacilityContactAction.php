<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Models\BsfContact;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Notifications\FacilityAudience;
use App\Services\Notifications\NotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * R3.7: an app admin revokes a verified facility's public contact, with a reason in their own
 * words. The row is deleted, which frees the contact for another facility; the audit entry
 * keeps its value and the reason, and the facility's administrators are told.
 */
class RevokeFacilityContactAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
        private readonly FacilityAudience $audience,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(BsfContact $contact, User $actor, string $reason): void
    {
        if (! Gate::forUser($actor)->allows('revoke', $contact)) {
            throw new AuthorizationException('Only an app admin can revoke a facility contact.');
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the contact is being revoked.']);
        }

        $facility = $contact->facility;

        DB::transaction(function () use ($contact, $facility, $actor, $reason): void {
            $contact->delete();

            $this->audits->record(
                code: 'FACILITY_CONTACT_REMOVED',
                subjectType: 'blood_service_facilities',
                subjectId: $facility->bsf_id,
                description: "Revoked contact {$contact->contact} of {$facility->display_name}",
                details: ['contact' => $contact->contact, 'kind' => $contact->kind->value, 'by' => 'app_admin', 'reason' => $reason],
                actor: $actor,
                actorRole: AccountRole::AppAdministrator->value,
            );

            $this->notifications->create(
                code: 'FACILITY_CONTACT_REVOKED',
                payload: [
                    'facility_id' => $facility->bsf_id,
                    'contact' => $contact->contact,
                    'kind' => $contact->kind->value,
                    'reason' => $reason,
                ],
                recipients: $this->audience->for($facility, administratorsOnly: true),
            );
        });
    }
}
