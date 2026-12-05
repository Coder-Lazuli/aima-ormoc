<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * A published blood request's aggregate progress (R7.4's public tier), from the same `PublicRequestRead` card as the
 * public request page. No patient, no slots, no handling facility. The status is both the code and the word the web
 * shows; whether the requesting facility takes donations is there because a blood station does not (R3.1).
 *
 * @mixin stdClass
 */
class BloodRequestResource extends JsonResource
{
    public static $wrap = 'data';

    /** @param  array<string, mixed>  $card  A `PublicRequestRead` card. */
    public function __construct(array $card)
    {
        parent::__construct((object) $card);
    }

    /**
     * @return array{reference: string, status: string, status_label: string, facility_name: string, facility_logo_url: ?string, facility_initials: ?string, blood_group: string, donations_needed: int, donations_ongoing: int, units_ready_on_site: int, accepts_donations: bool, is_emergency: bool, published_at: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string */
            'reference' => $this->reference,
            /** @var string The request's status code, for example `PENDING`. */
            'status' => $this->status_code,
            /** @var string The status in words, as the public page shows it. */
            'status_label' => $this->status,
            /** @var string The requesting facility. */
            'facility_name' => $this->requesting_facility,
            /** @var string|null The requesting facility's logo URL, or null when it has none. */
            'facility_logo_url' => $this->requesting_facility_logo_url,
            /** @var string|null Up to two capitals from the facility's name, to draw when there is no logo or it will not load. */
            'facility_initials' => $this->requesting_facility_initials,
            /** @var string For example `O+`. */
            'blood_group' => $this->blood_type.($this->rh_factor === 'NEGATIVE' ? '-' : '+'),
            /** @var int Donations still needed. */
            'donations_needed' => $this->donations_needed,
            /** @var int Donations in progress. */
            'donations_ongoing' => $this->donations_ongoing,
            /** @var int Units ready on site. */
            'units_ready_on_site' => $this->units_ready,
            /** @var bool False for a blood station, which does not collect donations. */
            'accepts_donations' => $this->requesting_facility_accepts_donations,
            /** @var bool */
            'is_emergency' => $this->is_emergency,
            /** @var string|null When the request was published. */
            'published_at' => $this->published_at,
        ];
    }
}
