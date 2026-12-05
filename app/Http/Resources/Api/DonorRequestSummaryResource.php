<?php

namespace App\Http\Resources\Api;

use App\Enums\BloodRequestStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * A blood request in the donor's feed (R7.4's donor tier, B89), from `DonorRequestRead::feedFor`, the list the donor
 * panel's Home and Requests page show: the aggregate card, for the donor's exact blood type (the compatibility chart is gone, owner, 2026-11-07).
 * The request's own page (`DonorRequestResource`) carries the guidance, the locations and the share link. No patient,
 * no slots, no handling facility. All wording is display text, so it is a plain string in the contract.
 *
 * @mixin stdClass
 */
class DonorRequestSummaryResource extends JsonResource
{
    public static $wrap = 'data';

    /** @param  array<string, mixed>  $card  A `DonorRequestRead::feedFor` entry. */
    public function __construct(array $card)
    {
        parent::__construct((object) $card);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string */
            'reference' => $this->reference,
            /** The status code. The scoped feed lists pending requests only; all-requests cards carry their own. */
            'status' => $this->status_code ?? BloodRequestStatus::Pending->value,
            /** @var string The status in words, as the donor panel shows it. */
            'status_label' => $this->status,
            /** @var string The requesting facility, or `Requesting facility unavailable` when it is not active. */
            'facility_name' => $this->requesting_facility,
            /** @var string|null The requesting facility's logo URL, or null when it has none or is not active. */
            'facility_logo_url' => $this->requesting_facility_logo_url,
            /** @var string|null Up to two capitals from the facility's name, to draw when there is no logo or it will not load; null when the facility is not active. */
            'facility_initials' => $this->requesting_facility_initials,
            /** @var string For example `O+`. */
            'blood_group' => $this->blood_type.($this->rh_factor === 'NEGATIVE' ? '-' : '+'),
            /** @var int Donations still needed. */
            'donations_needed' => $this->donations_needed,
            /** @var int Donations in progress. */
            'donations_ongoing' => $this->donations_ongoing,
            /** @var int Units ready on site. */
            'units_ready_on_site' => $this->units_ready,
            /** @var bool|null False for a blood station, which does not collect donations; null when the facility is not active. */
            'accepts_donations' => $this->requesting_facility_accepts_donations,
            /** @var bool */
            'is_emergency' => $this->is_emergency,
        ];
    }
}
