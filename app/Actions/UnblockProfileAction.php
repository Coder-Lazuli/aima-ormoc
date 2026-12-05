<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Enums\ProfileBlockStatus;
use App\Models\Profile;
use App\Models\User;
use App\Services\Access\GrantableAccess;
use App\Services\Access\ManageableAccounts;
use App\Services\AuditService;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnblockProfileAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * The reasons a profile may be unblocked, and who may use each (decision D7). A new case is
     * one more entry here. The reason identifies the branch and the branch the actor: each panel
     * offers only its own reasons, and this action refuses any other pairing. The audit keeps the
     * reason in details.reason.
     *
     *  - re_consent: whoever may lift the person's block (R2.2: an app admin, or a blood bank administrator
     *    for a donor), from the person's details page. Tells the person.
     *  - resumed_processing: facility staff, for a donation attempt. Tells nobody.
     *  - registration: whoever may register people, as part of registering the person (they asked
     *    to be registered). Tells nobody; the person is sent a password reset link.
     */
    private function mayUse(string $reason, User $actor, Profile $profile): ?string
    {
        return match ($reason) {
            're_consent' => app(ManageableAccounts::class)->canLiftBlock($actor, $profile) ? null : 'You may not unblock this profile for re-consent.',
            'resumed_processing' => $actor->bsfStaffAccount === null ? 'Only facility staff may unblock a profile for resumed processing.' : null,
            'registration' => app(GrantableAccess::class)->canGrantAnything($actor) ? null : 'Only someone who may register people can unblock a profile for registration.',
            default => 'The selected unblock reason is invalid.',
        };
    }

    /**
     * Restore a blocked profile without reactivating its suspended accounts.
     *
     * @throws ValidationException
     */
    public function handle(Profile $profile, string $reason, ?User $actor = null, ?string $actorRole = null): Profile
    {
        return DB::transaction(function () use ($profile, $reason, $actor, $actorRole): Profile {
            $actor ??= auth()->user();

            if ($actor === null) {
                throw ValidationException::withMessages([
                    'actor' => 'Unblocking a profile requires an authenticated actor.',
                ]);
            }

            $profile->refresh();

            if ($profile->block_status !== ProfileBlockStatus::Blocked) {
                throw ValidationException::withMessages([
                    'block_status' => 'This profile is not blocked.',
                ]);
            }

            // D7 pairing: the reason identifies the branch, and the branch identifies the actor.
            // A hybrid admin/staff account may take either branch; no account may take one it
            // does not hold.
            if (($refusal = $this->mayUse($reason, $actor, $profile)) !== null) {
                throw ValidationException::withMessages(['reason' => $refusal]);
            }

            $users = $profile->users()->get();

            $profile->update([
                'block_status' => ProfileBlockStatus::Active,
            ]);

            $profile->increment('version');

            $this->audits->record(
                code: 'PROFILE_UNBLOCKED',
                subjectType: 'profiles',
                subjectId: $profile->id,
                description: "Unblocked profile {$profile->full_name} ({$reason})",
                details: ['reason' => $reason],
                actor: $actor,
                actorRole: $actorRole,
            );

            if ($reason === 're_consent') {
                $this->notifications->create(
                    code: 'PROFILE_UNBLOCKED',
                    payload: [
                        'profile_id' => $profile->id,
                        'reason' => $reason,
                    ],
                    recipients: $users->map(
                        fn (User $user): NotificationRecipient => new NotificationRecipient($user, AccountRole::All),
                    ),
                );
            }

            return $profile;
        });
    }
}
