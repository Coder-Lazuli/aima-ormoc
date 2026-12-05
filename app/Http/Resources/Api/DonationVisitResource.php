<?php

namespace App\Http\Resources\Api;

use App\Enums\DonationAttemptStatus;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One finished visit in the donor's own history (R4.3). Built from the same attempts the donor panel lists
 * (`DonorSelfServiceRead::historyAttempts`), whose timeline already leaves out what is a facility's own log (B76), so
 * this Resource only picks the fields that leave the server: no staff, no notes, no screening detail.
 *
 * @mixin DonationAttempt
 */
class DonationVisitResource extends JsonResource
{
    /**
     * @return array{id: string, facility_name: string, donation_date: ?string, started_at: ?string, ended_at: ?string, status: string, status_label: string, outcome: ?string, source: string, blood_group: ?string, stages: list<array{stage_name: string, description: string, occurred_at: ?string}>}
     */
    public function toArray(Request $request): array
    {
        $bloodGroup = null;
        if ($this->blood_type) {
            $bloodGroup = $this->blood_type.($this->rh_factor === 'NEGATIVE' ? '-' : '+');
        }

        return [
            'id' => (string) $this->getKey(),
            'facility_name' => $this->bloodBank?->display_name ?? 'Facility not recorded',
            'donation_date' => ($this->ended_at ?? $this->started_at)?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'status' => $this->status->value,
            /** @var string Display text; it may change wording, so the contract is a plain string. */
            'status_label' => $this->status->getLabel(),
            /** @var string|null `donated`, `deferred` or `cancelled`; null while the visit has no outcome. */
            'outcome' => match ($this->status) {
                DonationAttemptStatus::Donated => 'donated',
                DonationAttemptStatus::Deferred => 'deferred',
                DonationAttemptStatus::DonorCancelled, DonationAttemptStatus::BloodBankCancelled => 'cancelled',
                default => null,
            },
            /** @var string Display text, `Blood drive` or `Facility visit`. */
            'source' => $this->from_blood_drive_id !== null ? 'Blood drive' : 'Facility visit',
            /** @var string|null Null when no blood type was recorded at that visit. */
            'blood_group' => $bloodGroup,
            /** @var list<array{stage_name: string, description: string, occurred_at: string}> The steps staff recorded, in order. `stage_name` is display text; new stages are added over time, so it is a plain string. */
            'stages' => self::stagesOf($this->resource),
        ];
    }

    /**
     * The steps staff recorded on a visit, in order. Shared with the current visit, so both say the same thing.
     *
     * @return list<array{stage_name: string, description: string, occurred_at: ?string}>
     */
    public static function stagesOf(DonationAttempt $attempt): array
    {
        return $attempt->timeline->map(fn (DonationAttemptTimeline $entry): array => [
            'stage_name' => $entry->action->getLabel(),
            'description' => $entry->description ?? $entry->action->getLabel(),
            'occurred_at' => $entry->occured_at?->toIso8601String(),
        ])->values()->all();
    }
}
