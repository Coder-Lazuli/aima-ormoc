<?php

namespace App\Actions;

use App\Models\BsfContact;
use App\Models\User;
use App\Services\AuditService;
use App\Support\ActorRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * R3.7: a facility administrator removes one of their facility's contacts, at once and
 * without a replacement; the facility may be left with none. The row is deleted, which frees
 * the contact for another facility; the audit entry keeps its value.
 */
class RemoveFacilityContactAction
{
    public function __construct(private readonly AuditService $audits) {}

    /**
     * @throws AuthorizationException
     */
    public function handle(BsfContact $contact, User $actor): void
    {
        $facility = $contact->facility;

        if (! Gate::forUser($actor)->allows('manageContacts', $facility)) {
            throw new AuthorizationException('You are not allowed to change this facility\'s contacts.');
        }

        DB::transaction(function () use ($contact, $facility, $actor): void {
            $contact->delete();

            $this->audits->record(
                code: 'FACILITY_CONTACT_REMOVED',
                subjectType: 'blood_service_facilities',
                subjectId: $facility->bsf_id,
                description: "Removed contact {$contact->contact} from {$facility->display_name}",
                details: ['contact' => $contact->contact, 'kind' => $contact->kind->value, 'by' => 'facility_administrator'],
                actor: $actor,
                actorRole: ActorRole::forFacilityStaff($actor->bsfStaffAccount)->value,
            );
        });
    }
}
