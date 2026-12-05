<?php

namespace App\Actions;

use App\Enums\DonationSearchBlocker;
use App\Models\Donor;
use App\Models\Profile;
use App\Support\DonationProfileMatch;
use App\Support\DonorAge;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * R4.1: the search at the start of recording a donation attempt.
 *
 * It looks across every profile, not only people without an account, because
 * the person at the desk may be a donor, a user or staff. A person is
 * pickable when they have no donor record yet, or are a donor who could be
 * started on an attempt today; otherwise they are listed with the one reason.
 * Eligibility is the model's own derivation, so this list cannot disagree
 * with the action that starts the attempt.
 *
 * A donor account code (the scanned UUID, R8.1) finds that one person.
 *
 * A blocked profile (R2.2) is found, as it is when registering a user, and can
 * be picked: staff are told that the person taking part counts as their consent
 * to unblock (R2.3, `resumed_processing`). Blocking is the person's withdrawal
 * of consent, so being here to donate is them giving it back.
 */
class SearchProfilesForDonationAction
{
    public const MIN_TERM_LENGTH = 3;

    public const LIMIT = 25;

    /** Said to staff when they pick, or are carried over to, a blocked person. */
    public static function blockedNotice(): string
    {
        return 'This person\'s profile is blocked. Their taking part in this donation counts as their consent, and starting the attempt unblocks it.';
    }

    /**
     * @return Collection<int, DonationProfileMatch>
     */
    public function handle(?string $term): Collection
    {
        $term = trim((string) $term);

        if (Str::isUuid($term)) {
            $profile = Donor::findByAccountCode($term, includeBlocked: true)?->profile;

            return $profile === null ? collect() : $this->withBlockers(collect([$profile]));
        }

        if (mb_strlen($term) < self::MIN_TERM_LENGTH) {
            return collect();
        }

        $words = preg_split('/\s+/', $term) ?: [];

        $profiles = Profile::query()
            ->where(function (Builder $names) use ($words): void {
                foreach ($words as $word) {
                    $like = '%'.addcslashes($word, '\\%_').'%';

                    $names->where(function (Builder $column) use ($like): void {
                        $column->where('last_name', 'like', $like)
                            ->orWhere('first_name', 'like', $like)
                            ->orWhere('middle_name', 'like', $like)
                            ->orWhere('suffix', 'like', $like);
                    });
                }
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(self::LIMIT)
            ->get();

        return $this->withBlockers($profiles);
    }

    /**
     * The person staff typed the details of, when they are already a profile.
     *
     * The wizard carries a pickable match over as if staff had picked them from
     * the search, with a notification, instead of creating a second profile; a
     * match that cannot be picked (currently donating, not eligible) is refused
     * with the reason. A blocked match carries the blocked notice.
     */
    public function matchIdentity(?string $lastName, ?string $firstName, ?string $middleName, ?string $suffix, ?string $sex, ?string $birthdate): ?DonationProfileMatch
    {
        $profile = Profile::findByIdentity($lastName, $firstName, $middleName, $suffix, $sex, $birthdate);

        return $profile === null ? null : $this->matchProfile($profile);
    }

    /**
     * One profile as the search would show it: its donor record and why it
     * cannot be picked, if it cannot.
     */
    public function matchProfile(Profile $profile): DonationProfileMatch
    {
        return $this->withBlockers(collect([$profile]))->first();
    }

    /**
     * One query each for donors and eligibility across the whole page, not per person. A donor who is
     * not eligible (deferred, donating at any facility or inside the donation interval) is one word,
     * never which (B75).
     *
     * @param  Collection<int, Profile>  $profiles
     * @return Collection<int, DonationProfileMatch>
     */
    private function withBlockers(Collection $profiles): Collection
    {
        $donors = Donor::query()
            ->whereIn('profile_id', $profiles->map(fn (Profile $profile) => $profile->getKey())->all())
            ->get()
            ->keyBy('profile_id');

        $donorIds = $donors->map(fn (Donor $donor) => $donor->getKey())->values()->all();

        $eligible = array_flip(
            Donor::query()->whereIn('id', $donorIds)->eligibleForAttempt()->pluck('id')->all(),
        );

        return $profiles->map(function (Profile $profile) use ($donors, $eligible): DonationProfileMatch {
            $donor = $donors->get($profile->getKey());

            return new DonationProfileMatch($profile, $donor, match (true) {
                // R4.1: past the oldest age to donate, with a donor record or without one.
                filled($profile->birthdate) && DonorAge::tooOldOn($profile->birthdate, now()) => DonationSearchBlocker::NotAvailable,
                $donor === null, isset($eligible[$donor->getKey()]) => null,
                default => DonationSearchBlocker::NotAvailable,
            });
        })->values();
    }
}
