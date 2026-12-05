<?php

namespace App\Actions;

use App\Enums\BsfStaffRole;
use App\Enums\ContactAvailability;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Enums\UserStatus;
use App\Models\AppAdminAccount;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Profile;
use App\Models\User;
use App\Services\Access\GrantableAccess;
use App\Services\Access\ManageableAccounts;
use App\Services\AuditService;
use App\Support\DonorAge;
use BackedEnum;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegisterAccountAction
{
    /**
     * Find candidate profiles for the in-person identity search.
     *
     * Every word of the term must match one of the name columns, so "juan cruz"
     * finds Juan Dela Cruz. The birthdate is matched too unless the caller asks
     * for a name-only search (the admin Add User wizard does).
     *
     * @return Collection<int, Profile>
     */
    public function searchProfiles(?string $term, bool $includeBirthdate = true, bool $donorsOnly = false): Collection
    {
        $term = trim((string) $term);

        if ($term === '') {
            return collect();
        }

        $words = preg_split('/\s+/', $term) ?: [];

        return Profile::query()
            ->where(function (Builder $query) use ($words, $term, $includeBirthdate): void {
                $query->where(function (Builder $names) use ($words): void {
                    foreach ($words as $word) {
                        $names->where(function (Builder $column) use ($word): void {
                            $column->where('last_name', 'like', "%{$word}%")
                                ->orWhere('first_name', 'like', "%{$word}%")
                                ->orWhere('middle_name', 'like', "%{$word}%")
                                ->orWhere('suffix', 'like', "%{$word}%");
                        });
                    }
                });

                if ($includeBirthdate) {
                    $query->orWhereDate('birthdate', $term);
                }
            })
            ->whereDoesntHave('users')
            ->when($donorsOnly, fn (Builder $query) => $query->whereIn('id', Donor::query()->select('profile_id')))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(25)
            ->get();
    }

    /**
     * Resolve whether a contact can be claimed, using the R1.2 predicate:
     * a contact verified to any account is blocked, an unverified contact
     * with a user claim is a conflict, and anything else (donor-only or
     * unclaimed) is available.
     */
    public function contactAvailability(string $contact): ContactAvailability
    {
        $row = Contact::byValue(trim($contact))->first();

        if ($row?->verified_at !== null) {
            return ContactAvailability::VerifiedElsewhere;
        }

        return $row?->claiming_user_id !== null
            ? ContactAvailability::UnverifiedConflict
            : ContactAvailability::Available;
    }

    /**
     * Register a new user account, creating the profile first when no
     * existing profile was matched in the identity search, then optionally
     * claiming any supplied contacts for the new user.
     *
     * The actor is required, not optional: R1.1 attributes the registration
     * to a staff member and `donor_accounts.created_by`/`updated_by` are
     * non-nullable references to the registering user.
     *
     * `access` (R1.16) selects which accesses to grant: `donor`, `app_admin`, and
     * `bsf_staff` (`bsf_verified_id` + `role`), at least one. Each grant is
     * authorized against the actor here, server-side, not only by the options the
     * form chose to show, and Donor needs an existing donor record.
     *
     * The account gets a random unusable password and `activation_pending`; its
     * owner chooses a password from a password reset link (R1.17, R1.21).
     *
     * @param  array{profile_id?: int|null, last_name?: string, first_name?: string, middle_name?: string, suffix?: string|null, sex?: string, birthdate?: string, barangay_id?: int|null, contacts?: list<array{kind: string|BackedEnum, contact: string}>, access?: array{donor?: bool, app_admin?: bool, bsf_staff?: array{bsf_verified_id?: int|string|null, role?: string|BackedEnum|null}|null}}  $data
     *
     * @throws ValidationException when the matched profile already owns an account, a supplied contact cannot be claimed, or no access is chosen
     * @throws AuthorizationException when the actor may not grant one of the requested accesses
     */
    public function handle(array $data, User $actor, ?string $actorRole = null): User
    {
        $access = $this->resolveAccess($data['access'] ?? null, $actor);

        return DB::transaction(function () use ($data, $actor, $actorRole, $access): User {
            $profile = $this->resolveProfile($data);

            if ($profile->users()->exists()) {
                throw ValidationException::withMessages([
                    'profile_id' => 'This profile already has an account linked to it.',
                ]);
            }

            // A blocked profile (R2.2) is registered only if the person asked to be, which unblocks it
            // in this same change, so an abandoned or failed registration leaves it blocked.
            if ($profile->block_status === ProfileBlockStatus::Blocked) {
                if (! (bool) ($data['unblock_blocked'] ?? false)) {
                    throw ValidationException::withMessages(['profile_id' => self::blockedProfileMessage()]);
                }

                app(UnblockProfileAction::class)->handle($profile, 'registration', $actor, $actorRole);
            }

            $user = User::create([
                'profile_id' => $profile->id,
                'password' => Str::random(64),
                'require_pw_change' => false,
                'activation_pending' => true,
                'status' => UserStatus::Unverified->value,
                'termsconditions_consented' => false,
                'verified_at' => null,
            ]);

            app(AuditService::class)->record(
                code: 'ACCOUNT_REGISTERED',
                subjectType: 'users',
                subjectId: $user->id,
                description: "Registered account for {$profile->full_name}",
                details: ['profile_id' => $profile->id],
                actor: $actor,
                actorRole: $actorRole,
            );

            $this->grantAccess($user, $profile, $access, $actor, $actorRole);

            $claimedContacts = [];

            foreach (($data['contacts'] ?? []) as $index => $contactData) {
                $this->claimContact(
                    user: $user,
                    contactData: (array) $contactData,
                    index: $index,
                    claimedContacts: $claimedContacts,
                    actor: $actor,
                    actorRole: $actorRole,
                );
            }

            $this->autoClaimDonorContacts($user, $claimedContacts);

            return $user;
        });
    }

    /**
     * After an OTP or manual-ID conflict override the contact has been proven
     * to the registering staff, so the new account takes it as verified
     * immediately (R1.4). A staleness override leaves it merely claimed.
     */
    public function adoptVerifiedContact(Contact $contact, User $registration): void
    {
        $contact->update([
            'claim_otp' => null,
            'claim_otp_expiry' => null,
            'claiming_user_id' => $registration->id,
            'user_claimed_at' => now(),
            'verified_at' => now(),
            'otp_resend_count' => 0,
            'failed_attempts' => 0,
        ]);
    }

    /**
     * Donor access is only for someone who already has a donor record: one is
     * created by a donation attempt (walk-in intake), never by registering an
     * account.
     */
    public static function donorRecordExists(?int $profileId): bool
    {
        return $profileId !== null && Donor::query()->where('profile_id', $profileId)->exists();
    }

    public static function donorRecordMessage(): string
    {
        return 'Donor access is only for people who already have a donor record, which is created at their first donation attempt. This person has none yet.';
    }

    /**
     * What to tell staff who are about to create a profile for someone who
     * already has a user account.
     */
    public static function blockedProfileMessage(): string
    {
        return 'This person\'s profile is blocked. They can be registered only if they asked to be, which unblocks it; otherwise it stays blocked until an app admin unblocks it after they re-consent.';
    }

    public static function duplicateIdentityMessage(Profile $existing): string
    {
        return "{$existing->full_name} already has a user account, so they cannot be added again.";
    }

    /**
     * R1.18: give an existing user more access. Each grant is held to the same checks as
     * at registration (what the actor may grant, and the donor-record rule), plus the
     * actor must reach the person (ManageableAccounts), and an access the person already
     * holds is refused.
     *
     * @param  array{donor?: bool, app_admin?: bool, bsf_staff?: array{bsf_verified_id?: int|string|null, role?: string|BackedEnum|null}|null}  $access
     *
     * @throws ValidationException when nothing is chosen, the person already holds it, or Donor lacks a donor record
     * @throws AuthorizationException when the actor may not grant it or may not reach the person
     */
    public function addAccess(User $user, array $access, User $actor, ?string $actorRole = null): void
    {
        $resolved = $this->resolveAccess($access, $actor);

        // Donor access needs only that the actor reaches the person (a blood bank reaches any donor);
        // staff and App Administrator access also need standing over their profile and contacts.
        $rules = app(ManageableAccounts::class);

        if (! $rules->canView($actor, $user) || (($resolved['bsf_staff'] !== null || $resolved['app_admin']) && ! $rules->canManage($actor, $user))) {
            throw new AuthorizationException('You are not allowed to change this person\'s access.');
        }

        DB::transaction(function () use ($user, $resolved, $actor, $actorRole): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->getKey());

            foreach ([
                'donor' => $resolved['donor'] && $user->donorAccount()->exists(),
                'app_admin' => $resolved['app_admin'] && $user->appAdminAccount()->exists(),
                'bsf_staff' => $resolved['bsf_staff'] !== null && $user->bsfStaffAccount()->exists(),
            ] as $key => $alreadyHeld) {
                if ($alreadyHeld) {
                    throw ValidationException::withMessages(['access' => 'This person already holds that access.']);
                }
            }

            $this->grantAccess($user, $user->profile, $resolved, $actor, $actorRole);
        });
    }

    /**
     * Normalize the requested accesses and authorize each one against the actor
     * (R1.16). Runs before the transaction so an unauthorized or empty request
     * writes nothing.
     *
     * @param  array{donor?: bool, app_admin?: bool, bsf_staff?: array{bsf_verified_id?: int|string|null, role?: string|BackedEnum|null}|null}|null  $access
     * @return array{donor: bool, app_admin: bool, bsf_staff: array{bsf_verified_id: int, role: string}|null}
     */
    private function resolveAccess(?array $access, User $actor): array
    {
        $grantable = app(GrantableAccess::class);

        $access ??= [];

        $bsf = $access['bsf_staff'] ?? null;
        $bsfFacilityId = filled($bsf['bsf_verified_id'] ?? null) ? (int) $bsf['bsf_verified_id'] : null;

        $resolved = [
            'donor' => (bool) ($access['donor'] ?? false),
            'app_admin' => (bool) ($access['app_admin'] ?? false),
            'bsf_staff' => null,
        ];

        if ($bsfFacilityId !== null) {
            $role = $bsf['role'] ?? BsfStaffRole::Staff->value;
            $role = $role instanceof BackedEnum ? $role->value : (string) $role;

            if (BsfStaffRole::tryFrom($role) === null) {
                throw ValidationException::withMessages(['access.bsf_staff.role' => 'The selected facility role is invalid.']);
            }

            if (! BsfVerified::query()->whereKey($bsfFacilityId)->exists()) {
                throw ValidationException::withMessages(['access.bsf_staff.bsf_verified_id' => 'The selected facility does not exist.']);
            }

            $resolved['bsf_staff'] = ['bsf_verified_id' => $bsfFacilityId, 'role' => $role];
        }

        if (! $resolved['donor'] && ! $resolved['app_admin'] && $resolved['bsf_staff'] === null) {
            throw ValidationException::withMessages(['access' => 'Choose at least one access to grant.']);
        }

        if (
            ($resolved['donor'] && ! $grantable->canGrantDonor($actor))
            || ($resolved['app_admin'] && ! $grantable->canGrantAppAdmin($actor))
            || ($resolved['bsf_staff'] !== null && ! $grantable->canGrantBsfStaff($actor, $resolved['bsf_staff']['bsf_verified_id']))
        ) {
            throw new AuthorizationException('You are not allowed to grant one of the selected accesses.');
        }

        return $resolved;
    }

    /**
     * Create the chosen access rows and audit each one beyond the registration
     * itself. Account creation by staff does not notify (R1.16, decisions.md).
     *
     * @param  array{donor: bool, app_admin: bool, bsf_staff: array{bsf_verified_id: int, role: string}|null}  $access
     */
    private function grantAccess(User $user, Profile $profile, array $access, User $actor, ?string $actorRole): void
    {
        $audits = app(AuditService::class);

        if ($access['donor']) {
            if (! self::donorRecordExists($profile->id)) {
                throw ValidationException::withMessages(['access' => self::donorRecordMessage()]);
            }

            $this->createDonorAccount($user, $actor);
        }

        if ($access['app_admin']) {
            $admin = AppAdminAccount::create([
                'user_id' => $user->id,
                'suspended' => false,
                'created_by' => $actor->appAdminAccount?->id,
            ]);

            $audits->record(
                code: 'APP_ADMIN_ACCOUNT_CREATED',
                subjectType: 'users',
                subjectId: $user->id,
                description: "Created an app admin account for {$profile->full_name}",
                details: ['app_admin_account_id' => $admin->id, 'profile_id' => $profile->id],
                actor: $actor,
                actorRole: $actorRole,
            );
        }

        if ($access['bsf_staff'] !== null) {
            $staff = BsfStaffAccount::create([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'bsf_verified_id' => $access['bsf_staff']['bsf_verified_id'],
                'role' => $access['bsf_staff']['role'],
                'suspended' => false,
                'created_by' => $actor->id,
                'created_at' => now(),
                'updated_by' => $actor->id,
                'updated_at' => now(),
            ]);

            $audits->record(
                code: 'BSF_STAFF_ACCOUNT_CREATED',
                subjectType: 'users',
                subjectId: $user->id,
                description: "Created a staff account for {$profile->full_name}",
                details: ['bsf_staff_account_id' => $staff->id],
                actor: $actor,
                actorRole: $actorRole,
            );
        }
    }

    /**
     * Open the donor role account for a freshly registered user.
     *
     * R1.14's role switcher, R2.1's status transitions, and R6.2/R6.3's
     * donor targeting all presuppose a `donor_accounts` row, so registration
     * creates it in the same transaction as the `users` row. No `donors` row
     * is created here: that still comes from walk-in intake or the first
     * donation attempt, and a registrant who has never donated is not yet
     * reachable through the R4.4 donor directory.
     */
    private function createDonorAccount(User $user, User $actor): DonorAccount
    {
        return DonorAccount::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'active_status' => DonorAccountStatus::Active->value,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array{profile_id?: int|null, last_name?: string, first_name?: string, middle_name?: string, suffix?: string|null, sex?: string, birthdate?: string, barangay_id?: int|null}  $data
     */
    private function resolveProfile(array $data): Profile
    {
        if (filled($data['profile_id'] ?? null)) {
            $profile = Profile::query()->find($data['profile_id']);

            if ($profile === null) {
                throw ValidationException::withMessages([
                    'profile_id' => 'The selected profile no longer exists.',
                ]);
            }

            return $profile;
        }

        // The same person is never given a second profile. Someone registered
        // without an account is carried over (the wizard shows who the account is
        // for); someone who already has an account cannot be added again.
        $existing = Profile::findByIdentity($data['last_name'] ?? null, $data['first_name'] ?? null, $data['middle_name'] ?? null, $data['suffix'] ?? null, $data['sex'] ?? null, $data['birthdate'] ?? null);

        if ($existing !== null) {
            if ($existing->users()->exists()) {
                throw ValidationException::withMessages([
                    'birthdate' => self::duplicateIdentityMessage($existing),
                ]);
            }

            return $existing;
        }

        // R1.16: a new person is at least 16, whatever way the action is reached. There is no upper age for a user.
        if (DonorAge::tooYoungOn($data['birthdate'], now())) {
            throw ValidationException::withMessages(['birthdate' => 'A person must be at least '.DonorAge::MINIMUM.'.']);
        }

        return Profile::create([
            'last_name' => $data['last_name'],
            'first_name' => $data['first_name'],
            'middle_name' => $data['middle_name'] ?? '',
            'suffix' => $data['suffix'] ?? null,
            'sex' => $data['sex'],
            'birthdate' => $data['birthdate'],
            'barangay_id' => $data['barangay_id'],
            'block_status' => ProfileBlockStatus::Active->value,
        ]);
    }

    /**
     * Claim one contact for the freshly registered user: a donor-only or
     * unclaimed row is adopted in place, otherwise a new row is created.
     * The claim stays unverified until the donor proves ownership (R1.3).
     *
     * @param  array{kind?: string|BackedEnum|null, contact?: string|null}  $contactData
     * @param  list<string>  $claimedContacts
     */
    private function claimContact(
        User $user,
        array $contactData,
        int $index,
        array &$claimedContacts,
        ?User $actor,
        ?string $actorRole,
    ): void {
        // R6.1 gates contact-channel delivery on `notify`; consent is the
        // enabling event (decisions.md, R6.1).
        $notify = (bool) $user->termsconditions_consented;

        $kind = $contactData['kind'] ?? null;
        $kind = $kind instanceof BackedEnum ? $kind->value : $kind;

        if (! in_array($kind, ['EMAIL', 'PHONE_NUMBER'], true)) {
            throw ValidationException::withMessages([
                "contacts.{$index}.kind" => 'The selected contact kind is invalid.',
            ]);
        }

        $contactValue = is_string($contactData['contact'] ?? null) ? trim($contactData['contact']) : '';

        if ($contactValue === '') {
            throw ValidationException::withMessages([
                "contacts.{$index}.contact" => 'The contact is required.',
            ]);
        }

        if (in_array($contactValue, $claimedContacts, true)) {
            throw ValidationException::withMessages([
                "contacts.{$index}.contact" => 'That contact is listed more than once in this registration.',
            ]);
        }

        $claimedContacts[] = $contactValue;

        $availability = $this->contactAvailability($contactValue);

        if ($availability === ContactAvailability::VerifiedElsewhere) {
            throw ValidationException::withMessages([
                "contacts.{$index}.contact" => 'That contact is verified to another account, so it cannot be claimed.',
            ]);
        }

        if ($availability === ContactAvailability::UnverifiedConflict) {
            throw ValidationException::withMessages([
                "contacts.{$index}.contact" => 'That contact has an unsettled claim by another account. Resolve the conflict before claiming it.',
            ]);
        }

        $existing = Contact::byValue($contactValue)->first();

        if ($existing !== null) {
            $existing->update([
                'claiming_user_id' => $user->id,
                'user_claimed_at' => now(),
                'notify' => $notify,
            ]);

            $claim = $existing;
        } else {
            $claim = Contact::create([
                'contact' => $contactValue,
                'kind' => $kind,
                'claiming_user_id' => $user->id,
                'user_claimed_at' => now(),
                'notify' => $notify,
                'created_at' => now(),
            ]);
        }

        app(AuditService::class)->record(
            code: 'CONTACT_CLAIMED',
            subjectType: 'users',
            subjectId: $user->id,
            description: "Claimed {$kind} contact {$contactValue} at registration",
            details: ['contact_id' => $claim->id, 'kind' => $kind],
            actor: $actor,
            actorRole: $actorRole,
        );
    }

    /**
     * Automatically claim the linked donor's previously claimed contacts that
     * staff did not already claim during this registration (R1.10).
     *
     * @param  list<string>  $claimedContacts  contact values staff claimed this registration
     */
    private function autoClaimDonorContacts(User $user, array $claimedContacts): void
    {
        $exceptContactIds = $claimedContacts === []
            ? []
            : Contact::query()->whereIn('contact', $claimedContacts)->pluck('id')->all();

        app(AutoClaimDonorContactsAction::class)->handle($user, $exceptContactIds);
    }
}
