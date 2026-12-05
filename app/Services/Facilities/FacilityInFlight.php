<?php

namespace App\Services\Facilities;

use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\Donor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * R3.1: what a verified facility has in flight, which is what suspending freezes and decommissioning settles. One
 * reading for both confirmations and for the decommission itself, so what the admin is told is what happens.
 */
class FacilityInFlight
{
    public const ATTEMPTS = 'attempts';

    public const ATTEMPTS_FOR_IT = 'attempts_for_it';

    public const REQUESTS = 'requests';

    public const UNITS_HELD = 'units_held';

    public const UNITS_RESERVED = 'units_reserved';

    public const UNITS_COMING = 'units_coming';

    public const UNITS_GOING = 'units_going';

    public const DRIVES_HOSTED = 'drives_hosted';

    public const DRIVES_PARTNER = 'drives_partner';

    /** The singular and plural of each count, in the order they are told. */
    private const WORDS = [
        self::ATTEMPTS => ['open donation attempt', 'open donation attempts'],
        self::ATTEMPTS_FOR_IT => ['donation in progress at another bank for it', 'donations in progress at other banks for it'],
        self::REQUESTS => ['open blood request', 'open blood requests'],
        self::UNITS_HELD => ['unit it holds (not yet issued)', 'units it holds (not yet issued)'],
        self::UNITS_RESERVED => ['of them reserved', 'of them reserved'],
        self::UNITS_COMING => ['unit on its way to it', 'units on their way to it'],
        self::UNITS_GOING => ['unit on its way from it', 'units on their way from it'],
        self::DRIVES_HOSTED => ['upcoming blood drive it hosts', 'upcoming blood drives it hosts'],
        self::DRIVES_PARTNER => ['upcoming blood drive it is a partner of, or invited to', 'upcoming blood drives it is a partner of, or invited to'],
    ];

    /** @return array<string, int> */
    public function counts(BsfVerified $facility): array
    {
        $id = $facility->getKey();
        $bsfId = $facility->bsf_id;

        $held = fn (): Builder => BloodUnit::query()->withoutGlobalScopes()->where('kept_by_verified_bsf', $id);

        return [
            self::ATTEMPTS => DonationAttempt::query()->withoutGlobalScopes()
                ->where('blood_bank_id', $id)
                ->whereIn('status', DonationAttemptStatus::openValues())
                ->count(),

            // Attempts at other banks aimed at its requests or its stock.
            self::ATTEMPTS_FOR_IT => DonationAttempt::query()->withoutGlobalScopes()
                ->where('blood_bank_id', '!=', $id)
                ->whereIn('status', DonationAttemptStatus::openValues())
                ->where(fn (Builder $query): Builder => $query
                    ->where('walkin_intended_bsf_id', $bsfId)
                    ->orWhereIn('request_id', BloodRequest::query()->withoutGlobalScopes()->where('from_verified_bsf_id', $id)->select('id')))
                ->count(),

            self::REQUESTS => BloodRequest::query()->withoutGlobalScopes()
                ->where('from_verified_bsf_id', $id)
                ->whereIn('status', [BloodRequestStatus::Pending->value, BloodRequestStatus::UnitsAssigned->value, BloodRequestStatus::UnitsOnSite->value])
                ->count(),

            self::UNITS_HELD => $held()
                ->whereIn('status', [BloodUnitStatus::Processing->value, BloodUnitStatus::Quarantined->value, BloodUnitStatus::Stored->value, BloodUnitStatus::ToDiscard->value])
                ->count(),

            // R4.2.10: a unit still in screening is set aside too, in a batch for another facility.
            self::UNITS_RESERVED => $held()
                ->whereIn('status', [BloodUnitStatus::Stored->value, BloodUnitStatus::Quarantined->value])
                ->whereNotNull('batch_id')
                ->count(),

            self::UNITS_COMING => BloodUnit::query()->withoutGlobalScopes()
                ->where('status', BloodUnitStatus::InTransit->value)
                ->setAsideFor($bsfId)
                ->where('kept_by_verified_bsf', '!=', $id)
                ->count(),

            // Custody stays with the sender until the receiver confirms.
            self::UNITS_GOING => $held()->where('status', BloodUnitStatus::InTransit->value)->count(),

            self::DRIVES_HOSTED => BloodDrive::query()
                ->where('headed_by_verified_bsf', $id)
                ->notCancelled()
                ->upcoming()
                ->count(),

            self::DRIVES_PARTNER => BloodDriveBsfPartner::query()
                ->where('partner_bsf_id', $id)
                ->whereHas('drive', fn (Builder $drive): Builder => $drive->notCancelled()->upcoming())
                ->count(),
        ];
    }

    /**
     * R3.1, R4.2.4: donors whose indefinite or permanent deferral this facility recorded. Nobody else can lift it, so it
     * stays in force when the facility is decommissioned. A temporary one ends by its date.
     */
    public function lastingDeferrals(BsfVerified $facility): int
    {
        return Donor::query()
            ->whereIn('deferral_status', [DeferralSeverity::Indefinite->value, DeferralSeverity::Permanent->value])
            ->whereIn('deferral_source_attempt_id', DonationAttempt::query()->withoutGlobalScopes()->where('blood_bank_id', $facility->getKey())->select('id'))
            ->count();
    }

    /**
     * The non-zero counts, each as a sentence fragment ("3 open donation attempts"), in telling order.
     *
     * @return list<string>
     */
    public function lines(BsfVerified $facility): array
    {
        return $this->linesFor($this->counts($facility));
    }

    /**
     * The same fragments for counts read earlier (what a decommission recorded when it started).
     *
     * @param  array<string, int>  $counts
     * @return list<string>
     */
    public function linesFor(array $counts): array
    {
        $lines = [];

        foreach (self::WORDS as $key => [$one, $many]) {
            $count = (int) ($counts[$key] ?? 0);

            if ($count > 0) {
                $lines[] = $count.' '.($count === 1 ? $one : $many);
            }
        }

        return $lines;
    }

    /** One sentence for a confirmation: what is in flight, or that nothing is. */
    public function summary(BsfVerified $facility): string
    {
        $lines = $this->lines($facility);

        return $lines === []
            ? 'Nothing is in flight for this facility.'
            : 'In flight: '.Str::of(implode('; ', $lines))->finish('.');
    }
}
