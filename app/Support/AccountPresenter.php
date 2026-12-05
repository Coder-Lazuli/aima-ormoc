<?php

namespace App\Support;

use App\Enums\BsfStaffRole;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Models\Contact;
use App\Models\Profile;
use App\Models\User;

/**
 * R1.18: how the Accounts list and details page describe a person: one badge per
 * access held, with its state, and one overall state badge.
 */
class AccountPresenter
{
    /**
     * One label per access the person can use, marked when a donor has deactivated theirs. A
     * suspended access is left out of the list (the details page shows it); a person with every
     * access suspended shows as Suspended instead. The BSF facility is not part of the label.
     *
     * @return list<string>
     */
    public static function accessBadges(User $user): array
    {
        $badges = [];

        if ($user->appAdminAccount !== null && ! $user->appAdminAccount->suspended) {
            $badges[] = 'App Admin';
        }

        if ($user->bsfStaffAccount !== null && ! $user->bsfStaffAccount->suspended) {
            $badges[] = $user->bsfStaffAccount->role === BsfStaffRole::Administrator->value ? 'BSF Admin' : 'BSF Staff';
        }

        $donor = self::donorStatus($user);

        if ($user->donorAccount !== null && $donor !== DonorAccountStatus::Suspended) {
            $badges[] = 'Donor'.($donor === DonorAccountStatus::Deactivated ? ' · deactivated' : '');
        }

        return $badges;
    }

    /** Active accesses look like the Active state; a deactivated one is greyed. */
    public static function accessColor(string $badge): string
    {
        return str_contains($badge, 'deactivated') ? 'gray' : 'success';
    }

    /** Whether the person holds accesses and every one of them is suspended. */
    private static function allAccessSuspended(User $user): bool
    {
        $suspended = array_filter([
            $user->appAdminAccount?->suspended,
            $user->bsfStaffAccount?->suspended,
            $user->donorAccount === null ? null : self::donorStatus($user) === DonorAccountStatus::Suspended,
        ], fn ($state) => $state !== null);

        return $suspended !== [] && ! in_array(false, $suspended, true);
    }

    private static function donorStatus(User $user): ?DonorAccountStatus
    {
        $status = $user->donorAccount?->active_status;

        return $status instanceof DonorAccountStatus ? $status : DonorAccountStatus::tryFrom((string) $status);
    }

    /**
     * R1.21, in priority order: Blocked, Suspended, No contact, Pending, Contact not verified, Active.
     */
    public static function stateLabel(User $user): string
    {
        if ($user->profile?->block_status === ProfileBlockStatus::Blocked) {
            return 'Blocked';
        }

        if (self::allAccessSuspended($user)) {
            return 'Suspended';
        }

        if ($user->contacts->isEmpty()) {
            return 'No contact';
        }

        if ($user->activation_pending) {
            return 'Pending';
        }

        return $user->contacts->whereNotNull('verified_at')->isEmpty() ? 'Contact not verified' : 'Active';
    }

    /**
     * What the list of people shows for a person, who may have no account: Blocked, else
     * "No account", else the account's own state (R1.21).
     */
    public static function personState(Profile $profile): string
    {
        if ($profile->block_status === ProfileBlockStatus::Blocked) {
            return 'Blocked';
        }

        return $profile->user === null ? 'No account' : self::stateLabel($profile->user);
    }

    public static function stateColor(string $label): string
    {
        return match ($label) {
            'Blocked', 'Suspended', 'No contact' => 'danger',
            'Pending' => 'info',
            'No account' => 'gray',
            'Contact not verified' => 'warning',
            'Active' => 'success',
            default => 'gray',
        };
    }

    /** The contact shown in the list: the first one the person claims. */
    public static function primaryContact(User $user): ?Contact
    {
        return $user->contacts->sortBy('id')->first();
    }

    /** How many more contacts the person claims than the one the list shows. */
    public static function moreContacts(User $user): int
    {
        return max(0, $user->contacts->count() - 1);
    }

    public static function contactLabel(User $user): ?string
    {
        $contact = self::primaryContact($user);

        return $contact === null ? null : $contact->contact.($contact->verified_at === null ? ' (unverified)' : '');
    }
}
