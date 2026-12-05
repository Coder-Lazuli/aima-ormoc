<?php

namespace App\Services\Donors;

use App\Enums\DonationAction;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Services\AuditService;
use App\Support\ActorRole;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * R4.1 (B29): a donor's recorded blood type follows the latest initial screening. A donor with none gets the type the
 * screening found; one that differs from the record replaces it, and the audit trail keeps the old type. A screening
 * that finds what is already on record changes nothing.
 *
 * Units of earlier donations keep the type they were collected under: only the record moves.
 */
class DonorBloodTypeRecord
{
    public function __construct(private readonly AuditService $audits) {}

    /**
     * The caller holds the donor row locked, in the same transaction as the screening or its correction.
     */
    public function followScreening(Donor $donor, string $type, string $rhFactor, BsfStaffAccount $actor, DonationAttempt $attempt): void
    {
        $this->apply($donor, $type, $rhFactor, $actor, $attempt);
    }

    /**
     * B29: a result recorded after its attempt ended, stated as found at $at. The donor's record follows it only when
     * no more recent result is on record, at this blood bank or any other: a donor who has since donated elsewhere keeps
     * what that screening found. Returns whether the record was changed (or filled).
     */
    public function followLateResult(Donor $donor, string $type, string $rhFactor, CarbonInterface $at, BsfStaffAccount $actor, DonationAttempt $attempt): bool
    {
        $latest = $this->latestResultAt($donor);

        if ($latest !== null && ! $at->greaterThan($latest)) {
            return false;
        }

        $this->apply($donor, $type, $rhFactor, $actor, $attempt);

        return true;
    }

    /** When the donor's most recent blood type result was found, from any of their attempts; null when none is on record. */
    private function latestResultAt(Donor $donor): ?CarbonInterface
    {
        $at = DonationAttemptTimeline::query()
            ->whereHas('donationAttempt', fn ($attempts) => $attempts->where('donor_id', $donor->getKey()))
            ->where(function ($entries): void {
                $entries->where('action', DonationAction::PassedInitialScreening->value)
                    ->orWhere(fn ($late) => $late->where('action', DonationAction::ScreeningResultRecorded->value)->whereNotNull('details->blood_type'));
            })
            ->orderByDesc('occured_at')
            ->value('occured_at');

        return $at === null ? null : Carbon::parse($at);
    }

    private function apply(Donor $donor, string $type, string $rhFactor, BsfStaffAccount $actor, DonationAttempt $attempt): void
    {
        if ($donor->blood_type === $type && $donor->rh_factor === $rhFactor) {
            return;
        }

        $before = $donor->blood_type === null || $donor->rh_factor === null ? null : $this->label($donor->blood_type, $donor->rh_factor);

        $donor->forceFill([
            'blood_type' => $type,
            'rh_factor' => $rhFactor,
            'version' => $donor->version + 1,
        ])->save();

        // A first type is the record's start, not a change of it.
        if ($before === null) {
            return;
        }

        $after = $this->label($type, $rhFactor);
        $actor->loadMissing('user');

        $this->audits->record(
            code: 'DONOR_BLOOD_TYPE_CHANGED',
            subjectType: 'donors',
            subjectId: $donor->getKey(),
            description: "Changed a donor's recorded blood type from {$before} to {$after}",
            details: ['from' => $before, 'to' => $after, 'donation_attempt_id' => $attempt->getKey()],
            actor: $actor->user,
            actorRole: ActorRole::forFacilityStaff($actor)->value,
        );
    }

    private function label(string $type, string $rhFactor): string
    {
        return $type.($rhFactor === 'POSITIVE' ? '+' : '-');
    }
}
