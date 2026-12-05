<?php

namespace App\Support;

use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorClaimedContact;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Collection;

/**
 * R4.1, R4.5: which steps of "Record donation attempt" a person still needs
 * after the profile step. One place decides, so the wizard only shows what this
 * says and the action that creates the attempt asks for the same things.
 *
 * - Contact: a new person always, and a donor with no account every time, because the
 *   contacts their record claims are reconfirmed at each attempt (R2.5). Someone with an
 *   account only when nothing can reach them: no contact on any account of theirs (a user
 *   whose contacts were all revoked, R1.12).
 * - Photo: a new person, or anyone without a stored photo. The default avatar
 *   is a stand-in, not a photo.
 */
final class DonationIntakeSteps
{
    /**
     * @return array{contact: bool, photo: bool}
     */
    public static function for(?Profile $profile): array
    {
        return [
            'contact' => self::contactNeeded($profile),
            'photo' => self::photoNeeded($profile),
        ];
    }

    public static function contactNeeded(?Profile $profile): bool
    {
        return $profile === null
            || ! $profile->users()->exists()
            || ! self::hasReachableContact($profile);
    }

    /**
     * The contacts a donor with no account has claimed, which staff reconfirm at each attempt
     * (R2.5): empty for a new person and for anyone with an account, whose contacts are the user's.
     *
     * @return Collection<int, DonorClaimedContact>
     */
    public static function claimsToReconfirm(?Profile $profile): Collection
    {
        if ($profile === null || $profile->users()->exists()) {
            return new Collection;
        }

        $donorId = Donor::query()->where('profile_id', $profile->getKey())->value('id');

        return $donorId === null
            ? new Collection
            : DonorClaimedContact::query()->where('donor_id', $donorId)->with('contact')->orderBy('contact_id')->get()
                ->filter(fn (DonorClaimedContact $claim): bool => $claim->contact !== null)
                ->values();
    }

    public static function photoNeeded(?Profile $profile): bool
    {
        return $profile === null || blank($profile->profile_img);
    }

    /**
     * The photo is required in production. In development and testing it can
     * be skipped, so the flow can be walked through without a picture each time.
     */
    public static function photoRequired(): bool
    {
        return ! app()->environment(['local', 'testing']);
    }

    /**
     * Whether anything on file can reach the person. Someone with an account is reached through
     * the contacts their account claims, verified or not, and only those: a donor record holds no
     * contact once there is an account (R4.5). Someone with none is reached through the contacts
     * their donor record claims.
     */
    public static function hasReachableContact(Profile $profile): bool
    {
        $userIds = $profile->users()->pluck('users.id')->all();

        if ($userIds !== []) {
            return Contact::query()->whereIn('claiming_user_id', $userIds)->exists();
        }

        $donorId = Donor::query()->where('profile_id', $profile->getKey())->value('id');

        return $donorId !== null
            && DonorClaimedContact::query()->where('donor_id', $donorId)->exists();
    }
}
