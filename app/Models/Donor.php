<?php

namespace App\Models;

use App\Enums\BsfStatus;
use App\Enums\ContactKind;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\DonorNotificationGroup;
use App\Enums\ProfileBlockStatus;
use App\Support\DonorAge;
use App\Support\DonorStanding;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\DonorFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Donor extends Model
{
    /** @use HasFactory<DonorFactory> */
    use HasFactory;

    /**
     * The standard donation interval every eligibility derivation shares
     * (R4.4's filter and R6.3's reminder). 90 days, expressed once.
     */
    public const DONATION_INTERVAL_DAYS = 90;

    protected $fillable = [
        'profile_id',
        'blood_type',
        'rh_factor',
        'deferral_status',
        'deferral_source_attempt_id',
        'deferred_until',
    ];

    protected function casts(): array
    {
        return [
            'deferral_status' => DeferralSeverity::class,
            'deferred_until' => 'date',
        ];
    }

    /**
     * R4.2.4: is a deferral blocking this donor right now? INDEFINITE and
     * PERMANENT never lapse; a TEMPORARY one stops blocking once its date has
     * passed, the same reading scopeCurrentlyEligible() makes in SQL.
     */
    public function isDeferred(?CarbonInterface $asOf = null): bool
    {
        return DonorStanding::deferralBlocksOn($this->deferral_status, $this->deferred_until, $asOf ?? now());
    }

    /**
     * The donor's standing: the date the donation interval clears and the date a deferral
     * clears, the day they pass the oldest age to donate, and what follows from them. The one definition
     * of "eligible" (see DonorStanding); `eligibility()` and every scope below state the same terms.
     *
     * The last donation is the `ended_at` of the latest DONATED attempt, which is the same
     * moment as its DONATED timeline entry's `occured_at`, backdated or not.
     */
    public function standing(): DonorStanding
    {
        $last = $this->donationAttempts()
            ->where('status', DonationAttemptStatus::Donated->value)
            ->whereNotNull('ended_at')
            ->latest('ended_at')
            ->first()?->ended_at;

        $lastOn = $last !== null ? CarbonImmutable::parse($last)->startOfDay() : null;

        $until = $this->deferral_status?->isTemporary() && $this->deferred_until !== null
            ? CarbonImmutable::parse($this->deferred_until)->startOfDay()
            : null;

        return new DonorStanding(
            $lastOn,
            $lastOn?->addDays(self::DONATION_INTERVAL_DAYS),
            $this->deferral_status,
            $until,
            filled($this->profile?->birthdate) ? CarbonImmutable::parse($this->profile->birthdate)->startOfDay() : null,
        );
    }

    /**
     * R4.2.4: record a deferral without ever weakening one already in force. A
     * donor permanently deferred at one visit must not be quietly downgraded to
     * 90 days by a later, milder finding (for instance a screening result that
     * arrives after the visit). A TEMPORARY deferral can still be extended.
     *
     * The donor's DEFERRED timeline entry is written by the caller either way;
     * this decides only what the donor row says.
     */
    public function applyDeferral(DeferralSeverity $severity, int $sourceAttemptId, CarbonInterface $at, ?CarbonInterface $until = null): void
    {
        // A TEMPORARY deferral ends on the date staff stated, or after the default length.
        $until = $severity->isTemporary()
            ? CarbonImmutable::parse($until ?? $at->copy()->addDays(DeferralSeverity::TEMPORARY_DAYS))->startOfDay()
            : null;

        if ($this->isDeferred($at)) {
            $rank = fn (DeferralSeverity $s): int => match ($s) {
                DeferralSeverity::Temporary => 1,
                DeferralSeverity::Indefinite => 2,
                DeferralSeverity::Permanent => 3,
            };

            $weaker = $rank($severity) < $rank($this->deferral_status);
            $sameTemporary = $severity->isTemporary() && $this->deferral_status->isTemporary();
            $sameLasting = $rank($severity) === $rank($this->deferral_status) && ! $severity->isTemporary();

            if ($weaker || $sameLasting) {
                return;
            }

            if ($sameTemporary) {
                // A temporary deferral can be extended, never shortened.
                if ($this->deferred_until !== null && $this->deferred_until->gte($until)) {
                    return;
                }
            }
        }

        $this->update([
            'deferral_status' => $severity,
            'deferral_source_attempt_id' => $sourceAttemptId,
            'deferred_until' => $until?->toDateString(),
        ]);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    /**
     * The linked user account, matched through the shared profile
     * (users.profile_id == donors.profile_id). Unique because profiles.id
     * is unique on users.
     */
    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'profile_id', 'profile_id');
    }

    /**
     * R4.4 requires each donor's contact info to be directly viewable for
     * outreach, but the donors table has no contact table of its own: a walk-in
     * donor's contacts live in `donor_claimed_contacts`, and a registered
     * donor's live in the account's `contacts`. The account's contacts are
     * returned when there are any; the donor record's claims only when there are
     * none. Each is labeled with where it came from.
     *
     * Lives here rather than in the directory's column or its view page because
     * both read it for the same reason, and the superseded-claim exclusion in
     * particular is a rule about the data, not about either screen.
     *
     * Callers eager-load `user.contacts` and `claimedContacts.contact`; this
     * reads only what is loaded.
     *
     * @return array<int, array{value: string, kind: ContactKind, source: string}>
     */
    public function contactLines(): array
    {
        // R4.5: what the person's own account holds is what to use. A contact only
        // a donor claimed (at the desk, never verified) is shown for someone with
        // no account contact, so it never sits beside, or contradicts, their own.
        $account = $this->accountContacts();

        $lines = $account->isNotEmpty()
            ? $account->map(fn (Contact $contact): array => self::contactLine($contact, 'account'))
            : $this->claimedDonorContacts()->map(fn (Contact $contact): array => self::contactLine($contact, 'donor record'));

        return $lines->values()->all();
    }

    /**
     * The contacts on the donor's user account, best way to reach them first: a verified number,
     * a verified email, then an unverified number, then an unverified email.
     *
     * @return Collection<int, Contact>
     */
    public function accountContacts(): Collection
    {
        return collect($this->user?->contacts ?? [])
            ->sortBy(fn (Contact $contact): int => $contact->reachPriority())
            ->values();
    }

    /**
     * The contacts the donor claimed on their donor record, before having a user account, in the
     * same order. Never shown beside the account's own in the directory (R4.5), but listed apart
     * on the donor's page.
     *
     * @return Collection<int, Contact>
     */
    public function claimedDonorContacts(): Collection
    {
        return $this->claimedContacts
            ->filter(fn (DonorClaimedContact $claim): bool => $claim->contact !== null)
            ->map(fn (DonorClaimedContact $claim): Contact => $claim->contact)
            ->sortBy(fn (Contact $contact): int => $contact->reachPriority())
            ->values();
    }

    /** The blood type and Rh factor together as written on a bag (O+, AB-); just the type when only that is known. */
    public function bloodGroup(): ?string
    {
        if (blank($this->blood_type)) {
            return null;
        }

        return match ($this->rh_factor) {
            'POSITIVE' => $this->blood_type.'+',
            'NEGATIVE' => $this->blood_type.'-',
            default => (string) $this->blood_type,
        };
    }

    /**
     * The kind rides along so a screen can show it as an icon (an envelope for
     * an email, a handset for a number) instead of restating the word.
     *
     * @return array{value: string, kind: ContactKind, source: string}
     */
    private static function contactLine(Contact $contact, string $source): array
    {
        return [
            'value' => $contact->contact,
            'kind' => $contact->kind,
            'source' => $source,
        ];
    }

    public function claimedContacts(): HasMany
    {
        return $this->hasMany(DonorClaimedContact::class, 'donor_id');
    }

    /**
     * Every attempt the donor has had, at any facility. Whether a donor may donate (an attempt in
     * progress, the last donation and the interval after it) is a rule of the whole network, so
     * this relation must not be narrowed to the facility the staff member is working in: inside a
     * panel Filament adds a tenancy scope to every DonationAttempt query, which would hide an
     * attempt at another facility and make that donor look available. A screen that shows a
     * facility's own attempts says so itself (a `blood_bank_id` condition), and the attempt's
     * details stay behind DonationAttemptPolicy.
     */
    public function donationAttempts(): HasMany
    {
        return $this->hasMany(DonationAttempt::class)->withoutGlobalScopes();
    }

    /**
     * The donor's most recent attempt, for the account lookup's facility
     * context. `bloodBank` is `donation_attempts.blood_bank_id` — the facility
     * that held the attempt, the same column R7.4 scopes
     * `donation_attempt_timeline` by — not `walkin_intended_bsf_id`, which is
     * where the unit was sent rather than where the donor was served.
     *
     * A donor with no attempt reads as null, which is a real state rather than
     * a missing one: walk-in intake (R1.1) creates the donor row before any
     * attempt exists.
     */
    public function latestDonationAttempt(): HasOne
    {
        return $this->hasOne(DonationAttempt::class)->latestOfMany()->with('bloodBank');
    }

    /**
     * R4.4, B75: the blood bank that recorded the donor's deferral, or null when its source is not known. Only that
     * bank sees the deferral's severity (and that one has lapsed); every other bank sees "Deferred". A directory row
     * carries it already as `deferral_blood_bank_id`; otherwise it is looked up across facilities, since inside a panel
     * a plain attempts query is narrowed to the viewer's own.
     */
    public function deferralBankId(): ?int
    {
        if (array_key_exists('deferral_blood_bank_id', $this->attributes)) {
            return $this->attributes['deferral_blood_bank_id'] === null ? null : (int) $this->attributes['deferral_blood_bank_id'];
        }

        if ($this->deferral_source_attempt_id === null) {
            return null;
        }

        $bankId = DonationAttempt::query()
            ->withoutGlobalScopes()
            ->whereKey($this->deferral_source_attempt_id)
            ->value('blood_bank_id');

        return $bankId === null ? null : (int) $bankId;
    }

    /**
     * R4.3, B75: the facility that recorded the deferral in force, for the donor's own app, so they know whom to ask.
     * Never shown to other blood banks, and the time and the reason are not part of it.
     *
     * @return array{name: string, decommissioned: bool}|null
     */
    public function deferralFacility(): ?array
    {
        if ($this->deferral_source_attempt_id === null || ! $this->isDeferred()) {
            return null;
        }

        $bank = DonationAttempt::query()
            ->withoutGlobalScopes()
            ->with('bloodBank')
            ->find($this->deferral_source_attempt_id)?->bloodBank;

        if ($bank === null) {
            return null;
        }

        return [
            'name' => (string) $bank->display_name,
            'decommissioned' => $bank->status === BsfStatus::Decommissioned,
        ];
    }

    public function deferralSourceAttempt(): BelongsTo
    {
        return $this->belongsTo(DonationAttempt::class, 'deferral_source_attempt_id');
    }

    /**
     * Donors whose profile does not have an account linked yet. Donors are
     * never facility-owned, so this is deliberately not scoped to a
     * facility: `donation_attempts` records attempt history, not ownership,
     * and R1.1's identity search matches any profile without an account.
     *
     * R2.2 excludes a blocked profile. The cascade in `BlockProfileAction`
     * suspends the accounts a profile already holds, which does nothing to a
     * profile that has never been registered — so without this a blocked
     * donor stays listed as a registration candidate forever, and clicking
     * through lands on a refusal rather than on the donor.
     */
    public function scopeAvailableForAccountRegistration(Builder $query): Builder
    {
        return $query
            ->whereDoesntHave('user')
            ->whereHas(
                'profile',
                fn (Builder $query): Builder => $query
                    ->where('block_status', ProfileBlockStatus::Active->value),
            );
    }

    /**
     * The donor a scanned account code belongs to, or null.
     *
     * A code is a donor account's id (R8.1). A person whose profile is blocked
     * (R2.2) withdrew consent to being processed, so a code of theirs finds
     * nobody, the same as the directory, unless the caller is the donation
     * search, which tells staff the person is blocked and what taking part does.
     */
    public static function findByAccountCode(string $code, bool $includeBlocked = false): ?self
    {
        $code = trim($code);

        if (! Str::isUuid($code)) {
            return null;
        }

        return static::query()
            ->whereHas('user.donorAccount', fn (Builder $account) => $account->whereKey($code))
            ->unless($includeBlocked, fn (Builder $donors) => $donors->whereHas('profile', fn (Builder $profile) => $profile->where('block_status', ProfileBlockStatus::Active->value)))
            ->first();
    }

    /**
     * Donors who may donate on a given day: the SQL face of DonorStanding, and the one scope
     * the others are built on. Three terms, all dates, as DonorStanding states them:
     *
     * - **not deferred on that day**: no deferral, or a TEMPORARY one whose `deferred_until`
     *   is on or before the day. INDEFINITE and PERMANENT never clear by themselves.
     * - **the interval has cleared**: the last completed donation (the latest DONATED
     *   attempt's `ended_at`) was on or before the day minus `DONATION_INTERVAL_DAYS`.
     * - **not past the oldest age**: the donor's birthdate is after the day minus 66 years, so 65 is
     *   included and nothing lifts it afterwards (R4.1, `DonorAge`).
     *
     * A donor with no DONATED attempt is eligible: there is no interval to satisfy. R6.3
     * excludes first-time donors from reminder *scheduling* only, because there is no
     * baseline to compute a reminder date from; that is not an eligibility statement, and a
     * never-donated donor is exactly who a blood bank wants to recruit.
     *
     * It is about the day and nothing else: not an attempt in progress (see
     * scopeEligibleForAttempt()), not the account, and not the time of day.
     */
    public function scopeEligibleOn(Builder $query, CarbonInterface $day): Builder
    {
        $mark = $this->intervalMarkPassedAt($day);

        return $query
            ->whereHas('profile', fn (Builder $profile): Builder => $profile->whereDate('profiles.birthdate', '>', DonorAge::pastOldestBirthdate($day)))
            ->where(function (Builder $query) use ($day): void {
                $query->whereNull('donors.deferral_status')
                    ->orWhere(function (Builder $query) use ($day): void {
                        $query->where('donors.deferral_status', DeferralSeverity::Temporary->value)
                            ->whereDate('donors.deferred_until', '<=', $day->toDateString());
                    });
            })
            ->whereDoesntHave(
                'donationAttempts',
                fn (Builder $attempt): Builder => $attempt
                    ->where('status', DonationAttemptStatus::Donated->value)
                    ->where('ended_at', '>=', $mark),
            );
    }

    /**
     * Donors who may be asked to donate today, per the single derivation R4.4's eligibility
     * filter and R6.3's reminder both use (scopeEligibleOn()).
     *
     * @param  CarbonInterface  $asOf  The day asked about; today by default.
     */
    public function scopeCurrentlyEligible(Builder $query, ?CarbonInterface $asOf = null): Builder
    {
        return $query->eligibleOn($asOf ?? now());
    }

    /**
     * R4.1: donors a blood bank may start a donation attempt for today. This is
     * the one definition the donation search shows and the start action
     * enforces, so the two cannot drift apart.
     *
     * Eligible by deferral and interval (scopeCurrentlyEligible()), and with no
     * attempt already in progress, since a donor may have at most one open
     * attempt (R4.1).
     *
     * Nothing about the donor's app account counts here. A suspended or
     * deactivated account limits their own access and notifications, never
     * what a blood bank may do with them in person (R2.1). A blocked profile is
     * a different matter and is excluded by the list itself (R2.2).
     */
    public function scopeEligibleForAttempt(Builder $query, ?CarbonInterface $asOf = null): Builder
    {
        return $query
            ->currentlyEligible($asOf)
            ->whereDoesntHave('donationAttempts', fn (Builder $attempt): Builder => $attempt->whereIn('status', DonationAttemptStatus::openValues()));
    }

    /**
     * Why a donor can or cannot be started on an attempt today, for the donor's
     * own page and the start action's refusal. Reads the same facts the scope
     * does; a test holds the two together.
     *
     * @return array{eligible: bool, open_attempt: DonationAttempt|null, too_old: bool, deferred: bool, deferred_until: CarbonInterface|null, last_donated_at: CarbonInterface|null, can_donate_again_on: CarbonInterface|null, earliest_eligible_on: CarbonInterface|null}
     */
    public function eligibility(?CarbonInterface $asOf = null): array
    {
        $asOf ??= now();

        $standing = $this->standing();

        $open = $this->donationAttempts()
            ->whereIn('status', DonationAttemptStatus::openValues())
            ->latest('started_at')
            ->first();

        $deferred = $this->isDeferred($asOf);

        // By date: the interval clears at the start of its day.
        $insideInterval = $standing->intervalClearsOn !== null
            && $standing->intervalClearsOn->toDateString() > $asOf->toDateString();

        return [
            'eligible' => $open === null && $standing->isEligibleOn($asOf),
            'open_attempt' => $open,
            'too_old' => $standing->isTooOldOn($asOf),
            'deferred' => $deferred,
            'deferred_until' => $deferred && $this->deferral_status?->isTemporary() ? $this->deferred_until : null,
            'last_donated_at' => $standing->lastDonatedOn,
            'can_donate_again_on' => $insideInterval ? $standing->intervalClearsOn : null,
            'earliest_eligible_on' => $standing->earliestEligibleOn(),
        ];
    }

    /**
     * Whether this donor may be started on an attempt today. Asks the database
     * the same question the list does, so a row cannot say one thing and the
     * action another.
     */
    public function isEligibleForAttempt(?CarbonInterface $asOf = null): bool
    {
        return static::query()
            ->whereKey($this->getKey())
            ->eligibleForAttempt($asOf)
            ->exists();
    }

    /**
     * R5.3-TAC14: the donors eligible by a blood drive's date.
     *
     * The same two terms as "may donate today" (scopeEligibleOn()), asked about the drive's
     * date instead of today's, so it looks forward: a donor whose 90-day mark falls two days
     * before the drive is eligible for it though not eligible *today*. That is R6.3's
     * `effective_eligible_date`, `GREATEST(last_donated_at + 90 days, deferred_until)`, applied
     * to the drive's own `start`.
     *
     * Only the account is added: R2.1, a deactivated or suspended account is not an audience.
     * An attempt in progress is deliberately not asked, since it says nothing about a date.
     *
     * @param  CarbonInterface  $driveStart  the drive's own start; only its date counts
     * @return Builder<Donor>
     */
    public function scopeEligibleByDriveDate(Builder $query, CarbonInterface $driveStart): Builder
    {
        return $query
            // The same two terms as everywhere (scopeEligibleOn()), pointed at the drive's
            // date. A TEMPORARY deferral that still runs on that date keeps the donor out
            // whether or not they have donated before: they could not attend.
            ->eligibleOn($driveStart)
            // R2.1: a deactivated or suspended account is not an audience.
            ->whereHas(
                'user.donorAccount',
                fn (Builder $query): Builder => $query->where(
                    'active_status',
                    DonorAccountStatus::Active->value,
                ),
            );
    }

    /**
     * R6.2: the donors a published request should be announced to.
     *
     * The same two terms as everywhere (scopeEligibleOn()) asked about today, or about
     * tomorrow from 17:00, plus what is particular to a request:
     *
     *  - Compatibility follows the compatibility chart up to Compatible (B89): a donor whose group can fill
     *    at least one slot the request still waits for (whole blood the same type, platelets the same ABO
     *    group, red cells and plasma by the chart), and an untyped donor is notified for everything
     *    (compatibility cannot be evaluated in either direction).
     *  - A donor with no DONATED attempt passes by default - the opposite of R6.3, which
     *    excludes them from reminder *scheduling* because it has no baseline to schedule from.
     *  - An active account, and no OPERATIONAL break running.
     *
     * Distance is deliberately absent: it belongs to R4.4's staff-facing directory, a pull
     * mechanism staff use to search. A push notification is not that.
     *
     * @param  CarbonInterface  $asOf  The instant of publication.
     */
    /**
     * R6.4: donors who have not switched off a group of operational notices. The break (R6.3) is read separately.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeNotMuted(Builder $query, DonorNotificationGroup $group): Builder
    {
        return $query->whereDoesntHave(
            'user.donorAccount.notificationOptOuts',
            fn (Builder $optOut): Builder => $optOut->where('group', $group->value),
        );
    }

    public function scopeMatchableForPublishedRequest(
        Builder $query,
        BloodRequest $request,
        ?CarbonInterface $asOf = null,
    ): Builder {
        $asOf ??= now();

        // v13: the donor's own R6.3 reminder goes out at 17:00 the day *before* their
        // eligible date, so from 17:00 today a donor one day short has already been told.
        // Both terms are therefore measured against tomorrow's date instead of today's.
        $day = $asOf->hour >= 17 ? $asOf->copy()->addDay() : $asOf->copy();

        return $query
            // The same two terms as everywhere (scopeEligibleOn()). Only INDEFINITE and
            // PERMANENT block outright; a TEMPORARY deferral is a date, and it is read there.
            ->eligibleOn($day)
            ->where(function (Builder $query) use ($request): void {
                $query->whereNull('donors.blood_type')
                    ->orWhere(function (Builder $query) use ($request): void {
                        $query->where('donors.blood_type', $request->blood_type)
                            ->where('donors.rh_factor', $request->rh_factor);
                    });
            })
            // R2.1: a deactivated or suspended account is not an audience.
            ->whereHas(
                'user.donorAccount',
                fn (Builder $query): Builder => $query->where(
                    'active_status',
                    DonorAccountStatus::Active->value,
                ),
            )
            // The donor's own general OPERATIONAL opt-out, and only while it
            // runs: an expired break stops suppressing without needing the row
            // to have been swept away first.
            ->whereDoesntHave(
                'user.donorAccount.operationalNotifBreak',
                fn (Builder $query): Builder => $query->where('break_until', '>', $asOf),
            )
            ->notMuted(DonorNotificationGroup::BloodRequests);
    }

    /**
     * The earliest instant at which a donation still blocks on $day: one that ended on or
     * after it has not cleared the interval by that date, and one before it has. The
     * `DATE(ended_at) + 90 days <= $day` of R6.3 as a timestamp, so the same query runs on
     * every driver.
     */
    private function intervalMarkPassedAt(CarbonInterface $day): CarbonInterface
    {
        return $day->copy()->startOfDay()->subDays(self::DONATION_INTERVAL_DAYS)->addDay();
    }
}
