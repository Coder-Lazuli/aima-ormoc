<?php

namespace App\Services\Donors;

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\User;
use App\Support\DonorAge;
use App\Support\Geo;
use Carbon\CarbonInterface;
use Filament\Support\Enums\IconSize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * @phpstan-type DonorVisit array{id: int, started_at: string, started_time: ?string, ended_at: ?string, status: string, status_value: string, status_color: string, status_icon: string, outcome: ?string, site_name: string, source: string, duration: ?string, timeline: list<array{action: string, description: string, occured_at: string}>}
 * @phpstan-type DonorProfile array{eligibility: string, eligibility_status: 'deferred'|'age_limit'|'waiting'|'first_donation'|'eligible', deferral: string, deferred_until: ?string, deferral_status: ?string, deferral_facility: ?string, eligible_on: ?string, days_since_donation: ?int}
 * @phpstan-type DonorStats array{total_donated: int, first_donated_at: ?string, last_donated_at: ?string, first_donated_on: ?string, last_donated_on: ?string, eligibility: string, eligibility_status: 'deferred'|'age_limit'|'waiting'|'first_donation'|'eligible', deferred_until: ?string}
 */
class DonorSelfServiceRead
{
    /**
     * @return DonorProfile
     */
    public function profile(User $user): array
    {
        // `profile_id` is selected so the standing can read the donor's birthdate (R4.1); without it a donor past the
        // oldest age to donate read as eligible.
        $donor = $user->donor()
            ->select(['id', 'profile_id', 'deferral_status', 'deferred_until', 'deferral_source_attempt_id'])
            ->first();

        // R4.3, B75: the facility that recorded a deferral in force, so the donor knows whom to ask.
        $facility = $donor?->deferralFacility();

        // The one definition of "eligible" (R6.3): the date comes from Donor::standing().
        $standing = $donor?->standing();
        $lastDonatedAt = $standing?->lastDonatedOn;
        $eligibleOn = $standing?->earliestEligibleOn();
        $blocked = $standing?->isDeferredForGood() ?? false;
        // R4.1: past the oldest age to donate; nothing lifts it, so it is told apart from a deferral.
        $pastAge = $standing?->isTooOldOn(now()) ?? false;

        $eligibilityStatus = match (true) {
            $blocked => 'deferred',
            $pastAge => 'age_limit',
            $eligibleOn !== null && $eligibleOn->gt(now()->startOfDay()) => 'waiting',
            $lastDonatedAt === null => 'first_donation',
            default => 'eligible',
        };
        $eligibility = match ($eligibilityStatus) {
            'deferred' => 'Currently deferred',
            'age_limit' => 'Over the donation age limit ('.DonorAge::MAXIMUM.')',
            'waiting' => 'Eligible from '.$eligibleOn->format('M j, Y'),
            'first_donation' => 'First donation: screening required',
            'eligible' => 'Eligible to donate',
        };

        return [
            'eligibility' => $eligibility,
            'eligibility_status' => $eligibilityStatus,
            'deferral' => $donor?->deferral_status?->getLabel() ?? 'None',
            'deferred_until' => $donor?->deferred_until?->format('M j, Y'),
            'deferral_status' => $donor?->deferral_status?->value,
            'deferral_facility' => $facility === null ? null : $facility['name'].($facility['decommissioned'] ? ' (decommissioned)' : ''),
            'eligible_on' => $eligibleOn?->format('M j, Y'),
            'days_since_donation' => $lastDonatedAt === null
                ? null
                : (int) $lastDonatedAt->startOfDay()->diffInDays(now()->startOfDay()),
        ];
    }

    /**
     * The Eligibility page's sentence for the donor's state, shared with the donor API so the two say the same.
     * Staff screening, not this sentence, decides whether a donation goes ahead.
     *
     * @param  array{eligibility_status: string, eligible_on: ?string, eligibility: string}  $profile  from profile()
     */
    public static function eligibilitySummary(array $profile): string
    {
        return match ($profile['eligibility_status']) {
            'eligible' => 'Ready for screening',
            'first_donation' => 'No completed donation recorded',
            'waiting' => 'Return for screening from '.$profile['eligible_on'],
            default => $profile['eligibility'],
        };
    }

    /**
     * The Overview's "Next donation" line, shared with the donor API so the two say the same. Staff screening, not
     * this line, decides whether a donation goes ahead.
     *
     * @param  array{eligibility_status: string, eligibility: string}  $stats  from stats()
     */
    public static function nextDonation(array $stats): string
    {
        return match ($stats['eligibility_status']) {
            'first_donation' => 'Visit a blood bank',
            'eligible' => 'Ready for screening',
            'deferred' => 'Speak with staff',
            default => $stats['eligibility'],
        };
    }

    /**
     * The facts the Eligibility page shows, with real dates for a client that formats them itself (the donor API).
     * Built on profile(), so the state, the deferral and the facility are the web's own, not a second reading.
     *
     * @return array{status: string, summary: string, eligible_date: ?string, deferral: string, deferral_status: ?string, deferred_until: ?string, deferral_ended: bool, deferral_facility: ?string, days_since_donation: ?int}
     */
    public function eligibilityDetails(User $user): array
    {
        $profile = $this->profile($user);
        $donor = $user->donor()->select(['id', 'profile_id', 'deferral_status', 'deferred_until'])->first();
        $deferredUntil = $donor?->deferred_until;

        return [
            'status' => $profile['eligibility_status'],
            'summary' => self::eligibilitySummary($profile),
            'eligible_date' => $donor?->standing()->earliestEligibleOn()?->toDateString(),
            'deferral' => $profile['deferral'],
            'deferral_status' => $profile['deferral_status'],
            'deferred_until' => $deferredUntil?->toDateString(),
            // The Eligibility page's own rule: a temporary deferral whose date has come reads as ended.
            'deferral_ended' => $profile['deferral_status'] === 'TEMPORARY'
                && $deferredUntil !== null
                && Carbon::parse($deferredUntil)->startOfDay()->lte(today()),
            'deferral_facility' => $profile['deferral_facility'],
            'days_since_donation' => $profile['days_since_donation'],
        ];
    }

    /**
     * The donor's home barangay coordinates, or null when there is no usable pin.
     *
     * R3.4: a barangay's coordinates are its centroid from the reference data,
     * not a boundary. A barangay without a pin gives no distance, so a donor
     * without one is listed locations by name and no distance is shown.
     *
     * This is the donor's home address, never the live-tracking location.
     *
     * @return array{latitude: float, longitude: float}|null
     */
    public function homeCoordinates(User $user): ?array
    {
        $barangay = $user->profile?->barangay;

        if ($barangay === null || ! Geo::hasPin((float) $barangay->latitude, (float) $barangay->longitude)) {
            return null;
        }

        return [
            'latitude' => (float) $barangay->latitude,
            'longitude' => (float) $barangay->longitude,
        ];
    }

    /** @return DonorVisit|null */
    public function currentVisit(User $user): ?array
    {
        $attempt = $this->currentVisitAttempt($user);

        return $attempt === null ? null : $this->visit($attempt);
    }

    /**
     * The visit still in progress, as the model the donor API's Resource reads. The same query as {@see currentVisit()},
     * with the same timeline (a facility's own log entries left out, B76).
     */
    public function currentVisitAttempt(User $user): ?DonationAttempt
    {
        return $this->attempts($user)
            ->whereIn('status', array_map(
                fn (DonationAttemptStatus $status): string => $status->value,
                array_filter(DonationAttemptStatus::cases(), fn (DonationAttemptStatus $status): bool => $status->isOpen()),
            ))
            ->first();
    }

    /** @return LengthAwarePaginator<int, DonorVisit> */
    public function history(User $user, array $filters = []): LengthAwarePaginator
    {
        return $this->historyAttempts($user, $filters)
            ->through(fn (DonationAttempt $attempt): array => $this->visit($attempt));
    }

    /**
     * The donor's finished visits, ten to a page, newest first, filtered by outcome and year. The one query behind the
     * donor panel's history and the donor API's, so what a donor may see (B76: no facility-only entries) is decided
     * once.
     *
     * @param  array{outcome?: mixed, year?: mixed}  $filters
     * @return LengthAwarePaginator<int, DonationAttempt>
     */
    public function historyAttempts(User $user, array $filters = []): LengthAwarePaginator
    {
        $status = $filters['outcome'] ?? 'all';
        $year = $filters['year'] ?? null;

        $validStatuses = ['all', 'donated', 'deferred', 'cancelled'];
        if (! is_string($status) || ! in_array($status, $validStatuses, true)) {
            $status = 'all';
        }

        $query = $this->attempts($user)->whereNotNull('ended_at');

        if ($status === 'donated') {
            $query->where('status', DonationAttemptStatus::Donated->value);
        } elseif ($status === 'deferred') {
            $query->where('status', DonationAttemptStatus::Deferred->value);
        } elseif ($status === 'cancelled') {
            $query->whereIn('status', [
                DonationAttemptStatus::DonorCancelled->value,
                DonationAttemptStatus::BloodBankCancelled->value,
            ]);
        }

        if ((is_int($year) || (is_string($year) && ctype_digit($year)))
            && in_array((int) $year, $this->historyYears($user), true)) {
            $query->whereYear('started_at', (int) $year);
        }

        return $query->paginate(10);
    }

    /**
     * A single ended visit for the signed-in donor, used by the detail page.
     * Returns null when the attempt does not belong to this donor or is still open,
     * so the detail layer can 404 or redirect without leaking another donor's row.
     *
     * @return DonorVisit|null
     */
    public function visitFor(User $user, int $attemptId): ?array
    {
        $attempt = $this->attempts($user)
            ->whereNotNull('ended_at')
            ->where('id', $attemptId)
            ->first();

        return $attempt === null ? null : $this->visit($attempt);
    }

    /**
     * Home header aggregates. Takes the eligibility from profile(), which reads Donor::standing(), so the
     * date math lives in one place; the count/max queries stay independent of
     * the history() paginator.
     *
     * @return DonorStats
     */
    public function stats(User $user): array
    {
        $aggregate = $this->donatedTimeline($user)
            ->selectRaw('COUNT(*) as total_donated, MIN(occured_at) as first_donated_at, MAX(occured_at) as last_donated_at')
            ->first();
        $lastDonatedAt = $aggregate?->last_donated_at;
        $firstDonatedAt = $aggregate?->first_donated_at;
        $profile = $this->profile($user);

        return [
            'total_donated' => (int) ($aggregate?->total_donated ?? 0),
            'first_donated_at' => $firstDonatedAt === null
                ? null
                : Carbon::parse($firstDonatedAt)->format('M j, Y'),
            'last_donated_at' => $lastDonatedAt === null
                ? null
                : Carbon::parse($lastDonatedAt)->format('M j, Y'),
            // The same two days as real dates, for a client that formats them itself (the donor API).
            'first_donated_on' => $firstDonatedAt === null ? null : Carbon::parse($firstDonatedAt)->toDateString(),
            'last_donated_on' => $lastDonatedAt === null ? null : Carbon::parse($lastDonatedAt)->toDateString(),
            'eligibility' => $profile['eligibility'],
            'eligibility_status' => $profile['eligibility_status'],
            'deferred_until' => $profile['deferred_until'],
        ];
    }

    /** @return list<int> */
    public function historyYears(User $user): array
    {
        return DonationAttempt::query()
            ->whereIn('donor_id', $user->donor()->select('donors.id'))
            ->whereNotNull('ended_at')
            ->whereNotNull('started_at')
            ->selectRaw('DISTINCT YEAR(started_at) as year')
            ->orderByDesc('year')
            ->toBase()
            ->pluck('year')
            ->map(fn (mixed $year): int => (int) $year)
            ->all();
    }

    private function donatedTimeline(User $user): Builder
    {
        return DonationAttemptTimeline::query()
            ->whereHas('donationAttempt', fn (Builder $query): Builder => $query
                ->whereIn('donor_id', $user->donor()->select('donors.id')))
            ->where('action', DonationAction::Donated->value);
    }

    /**
     * Whether the donor has completed at least one donation. The home stats
     * stay hidden until then: zeros beside an untouched callout read as a
     * broken counter rather than information.
     */
    public function hasDonated(User $user): bool
    {
        return $this->donatedTimeline($user)->exists();
    }

    private function attempts(User $user): Builder
    {
        return DonationAttempt::query()
            ->select(['id', 'status', 'blood_type', 'rh_factor', 'blood_bank_id', 'from_blood_drive_id', 'started_at', 'ended_at'])
            ->whereIn('donor_id', $user->donor()->select('donors.id'))
            ->with([
                // The facility's name lives once on its shared row (R3.2), not on the role row.
                'bloodBank:id,bsf_id',
                'bloodBank.bsf:id,full_name,display_name',
                'timeline' => fn (HasMany $query): HasMany => $query
                    ->select(['donation_attempt_id', 'action', 'description', 'occured_at'])
                    // B76: a facility's reveal of the screening markers and a correction of a result are its own log, never the donor's.
                    ->whereNotIn('action', DonationAction::logOnlyValues())
                    ->orderBy('occured_at')->orderBy('id'),
            ])
            ->orderByDesc('started_at')->orderByDesc('id');
    }

    /** @return DonorVisit */
    private function visit(DonationAttempt $attempt): array
    {
        $startedAt = $attempt->started_at;
        $endedAt = $attempt->ended_at;

        return [
            'id' => $attempt->id,
            'started_at' => $startedAt?->format('M j, Y') ?? 'Date not recorded',
            'started_time' => $startedAt?->format('g:i A'),
            'ended_at' => $endedAt?->format('M j, Y g:i A'),
            'status' => $attempt->status->getLabel(),
            'status_value' => $attempt->status->value,
            'status_color' => $attempt->status->getColor(),
            'status_icon' => $attempt->status->getIcon()->getIconForSize(IconSize::Medium),
            'outcome' => match ($attempt->status) {
                DonationAttemptStatus::Donated => 'donated',
                DonationAttemptStatus::Deferred => 'deferred',
                DonationAttemptStatus::DonorCancelled, DonationAttemptStatus::BloodBankCancelled => 'cancelled',
                default => null,
            },
            'site_name' => $attempt->bloodBank?->display_name ?? 'Facility not recorded',
            'source' => $attempt->from_blood_drive_id !== null ? 'Blood drive' : 'Facility visit',
            'duration' => $this->visitDuration($startedAt, $endedAt),
            'timeline' => $attempt->timeline->map(fn (DonationAttemptTimeline $entry): array => [
                'action' => $entry->action->value,
                'description' => $entry->description,
                'occured_at' => $entry->occured_at->format('M j, Y g:i A'),
            ])->all(),
        ];
    }

    private function visitDuration(?CarbonInterface $startedAt, ?CarbonInterface $endedAt): ?string
    {
        if ($startedAt === null || $endedAt === null) {
            return null;
        }
        $minutes = (int) $startedAt->diffInMinutes($endedAt);
        if ($minutes < 60) {
            return "{$minutes} min";
        }
        $hours = (int) floor($minutes / 60);
        $remainder = $minutes % 60;

        return $remainder === 0 ? "{$hours}h" : "{$hours}h {$remainder}m";
    }
}
