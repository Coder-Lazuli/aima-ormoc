<?php

namespace App\Actions;

use App\Enums\AccountRole;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\Profile;
use App\Models\User;
use App\Services\Access\GrantableAccess;
use App\Services\Access\ManageableAccounts;
use App\Services\AccountLinks\AccountLinkService;
use App\Services\AuditService;
use App\Services\BloodRequests\UnverifiedRequestSettler;
use App\Services\Drafts\FormDrafts;
use App\Services\Notifications\NotificationRecipient;
use App\Services\Notifications\NotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BlockProfileAction
{
    public function __construct(
        private readonly AuditService $audits,
        private readonly AccountLinkService $links,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * A blood bank's administrator cannot block someone who is donating at another blood bank right now:
     * that bank's attempt is not theirs to disturb, and it would be left open on a blocked profile. They
     * can once it has ended. An attempt at their own facility does not stop them, and an app administrator
     * is not held to this (the block is the person's withdrawal of consent).
     *
     * @throws ValidationException
     */
    private function assertNotDonatingElsewhere(Profile $profile, ?User $actor): void
    {
        $facility = $actor?->bsfStaffAccount?->bsf_verified_id;

        if ($facility === null || app(GrantableAccess::class)->isActiveAppAdmin($actor)) {
            return;
        }

        // At any facility: inside a panel a plain attempts query is narrowed to the actor's own.
        $elsewhere = DonationAttempt::query()
            ->withoutGlobalScopes()
            ->whereIn('donor_id', Donor::query()->where('profile_id', $profile->getKey())->select('id'))
            ->whereIn('status', DonationAttemptStatus::openValues())
            ->where('blood_bank_id', '!=', $facility)
            ->exists();

        if ($elsewhere) {
            throw ValidationException::withMessages([
                'block_status' => 'This person is donating at another blood bank right now. Their profile can be blocked once that donation attempt has ended.',
            ]);
        }
    }

    /**
     * R2.2: blocking is the person's withdrawal of consent, so an attempt of theirs that is still open
     * ends with the block, as cancelled by the donor. A system entry (no staff member) records it.
     * Completed donations stay: their units and the safety record are not withdrawn. A paper request
     * an unverified facility's attempt created is cancelled with it (R5.2), whoever blocked.
     */
    private function endOpenAttempts(Profile $profile, ?User $actor): void
    {
        $attempts = DonationAttempt::query()
            ->withoutGlobalScopes()
            ->whereIn('donor_id', Donor::query()->where('profile_id', $profile->getKey())->select('id'))
            ->whereIn('status', DonationAttemptStatus::openValues())
            ->lockForUpdate()
            ->get();

        foreach ($attempts as $attempt) {
            $attempt->update([
                'status' => DonationAttemptStatus::DonorCancelled,
                'ended_at' => now(),
                'outcome_notes' => 'The donor\'s profile was blocked.',
                'updated_at' => now(),
                'version' => $attempt->version + 1,
            ]);

            $attempt->timeline()->create([
                'action' => DonationAction::DonorCancelled,
                'details' => ['reason' => 'profile_blocked'],
                'recorded_by' => null,
                'occured_at' => now(),
            ]);

            // A paper request only this attempt could fill ends with it (R5.2). Recorded by the bank
            // administrator who blocked, or as a system entry when an app administrator did.
            app(UnverifiedRequestSettler::class)->releaseFor($attempt, $actor?->bsfStaffAccount, 'The donation that created this request ended: the donor\'s profile was blocked.');
        }
    }

    /**
     * Block a profile and suspend every account linked to its user.
     *
     * @throws ValidationException
     */
    public function handle(Profile $profile, ?User $actor = null, ?string $actorRole = null): Profile
    {
        return DB::transaction(function () use ($profile, $actor, $actorRole): Profile {
            $profile->refresh();

            // R2.11: a person blocking their own profile is the withdrawal itself, so the rules for blocking
            // someone else (authority over their accesses, another bank's attempt) do not apply to them.
            $self = $actor !== null && (int) $actor->profile_id === (int) $profile->getKey();

            if ($actor !== null && ! $self && ! app(ManageableAccounts::class)->canBlockProfile($actor, $profile)) {
                throw new AuthorizationException('You may not block this profile.');
            }

            if ($profile->block_status !== ProfileBlockStatus::Active) {
                throw ValidationException::withMessages([
                    'block_status' => 'This profile is already blocked.',
                ]);
            }

            if ($self) {
                if (($refusal = app(ManageableAccounts::class)->ownBlockRefusal($actor)) !== null) {
                    throw ValidationException::withMessages(['block_status' => $refusal]);
                }
            } else {
                $this->assertNotDonatingElsewhere($profile, $actor);
            }

            $profile->update([
                'block_status' => ProfileBlockStatus::Blocked,
                'block_requested_at' => now(),
                'blocked_by' => ($actor ?? auth()->user())?->appAdminAccount?->id,
            ]);

            // A person who blocks themselves recorded no step of the attempt, so it ends as a system entry.
            $this->endOpenAttempts($profile, $self ? null : $actor);

            $users = $profile->users()->get();
            $accountsSuspended = [];

            foreach ($users as $user) {
                if ($user->appAdminAccount !== null) {
                    $user->appAdminAccount->update(['suspended' => true]);
                    $accountsSuspended[] = 'app_admin';
                }

                if ($user->bsfStaffAccount !== null) {
                    $user->bsfStaffAccount->update(['suspended' => true]);
                    $accountsSuspended[] = 'bsf_staff';
                }

                if ($user->donorAccount !== null) {
                    $user->donorAccount->update(['active_status' => DonorAccountStatus::Suspended->value]);
                    $user->donorAccount->increment('version');
                    $accountsSuspended[] = 'donor';
                }
            }

            $profile->increment('version');

            foreach ($users as $user) {
                $this->links->revokeIfLockedOut($user);

                // R8.4: a blocked person has withdrawn their data, and cannot reach the forms their unfinished entries belong to.
                app(FormDrafts::class)->discardAll($user);
            }

            $this->audits->record(
                code: 'PROFILE_BLOCKED',
                subjectType: 'profiles',
                subjectId: $profile->id,
                description: "Blocked profile {$profile->full_name}",
                details: ['accounts_suspended' => $accountsSuspended] + ($self ? ['self' => true] : []),
                actor: $actor,
                actorRole: $actorRole,
            );

            $this->notifications->create(
                code: 'PROFILE_BLOCKED',
                payload: [
                    'profile_id' => $profile->id,
                    'accounts_suspended' => $accountsSuspended,
                ],
                recipients: $users->map(
                    fn (User $user): NotificationRecipient => new NotificationRecipient($user, AccountRole::All),
                ),
            );

            return $profile;
        });
    }
}
