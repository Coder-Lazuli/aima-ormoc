<?php

namespace App\Http\Resources\Api;

use App\Models\DonationAttempt;
use App\Support\VisitStageGuidance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The visit the donor has in progress (R4.3): where they are checked in, which step they are waiting for, what to
 * expect from it, and the steps staff have recorded so far. The same visit and wording as the donor panel's Home
 * (`DonorSelfServiceRead::currentVisitAttempt`, `VisitStageGuidance`); no staff, no notes, no screening detail.
 *
 * @mixin DonationAttempt
 */
class CurrentVisitResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array{id: string, facility_name: string, started_at: ?string, status: string, status_label: string, waiting_for: ?string, instruction: string, source: string, stages: list<array{stage_name: string, description: string, occurred_at: ?string}>}
     */
    public function toArray(Request $request): array
    {
        $guidance = VisitStageGuidance::for($this->status->value);

        return [
            'id' => (string) $this->getKey(),
            'facility_name' => $this->bloodBank?->display_name ?? 'Facility not recorded',
            'started_at' => $this->started_at?->toIso8601String(),
            'status' => $this->status->value,
            /** @var string Display text; it may change wording, so the contract is a plain string. */
            'status_label' => $this->status->getLabel(),
            /** @var string|null The step the donor is waiting for, for example `interview`; null when no step is named. */
            'waiting_for' => $guidance['stage'] === '' ? null : $guidance['stage'],
            /** @var string What to expect from this step, in words for the donor. */
            'instruction' => $guidance['instruction'],
            /** @var string Display text, `Blood drive` or `Facility visit`. */
            'source' => $this->from_blood_drive_id !== null ? 'Blood drive' : 'Facility visit',
            /** @var list<array{stage_name: string, description: string, occurred_at: string}> The steps staff recorded, in order. `stage_name` is display text; new stages are added over time, so it is a plain string. */
            'stages' => DonationVisitResource::stagesOf($this->resource),
        ];
    }
}
