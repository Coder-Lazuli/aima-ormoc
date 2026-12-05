<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * A blood request as the signed-in donor sees it (R7.4's donor tier), from `DonorRequestRead` and the donor panel's
 * request page: the request's progress, what the donor's
 * own situation means for it (`RequestGuidance`), the blood banks they could give at (the requesting bank first, then
 * nearest to their home), and the link that shares it. No patient, no slots, no handling facility. All wording is
 * display text, so it is a plain string in the contract.
 *
 * @mixin stdClass
 */
class DonorRequestResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * @param  array<string, mixed>  $card  A `DonorRequestRead::findFor` request.
     * @param  array{state: string, message: ?string, site_name: ?string}  $guidance
     * @param  list<array<string, mixed>>  $locations  `DonorRequestRead::donationLocations`.
     */
    public function __construct(array $card, array $guidance, array $locations)
    {
        parent::__construct((object) [...$card, 'guidance' => $guidance, 'locations' => $locations]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string */
            'reference' => $this->reference,
            /** @var string The status code, for example `PENDING`. */
            'status' => $this->status_code,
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
            /** @var string|null When the request was published. */
            'published_at' => $this->published_at,
            /** @var string|null The link that shares the request's public card; null once it is closed. */
            'share_url' => $this->share_url,
            /** @var array{state: string, message: string|null} `state` is `visit` (a visit underway), `profile` (not eligible yet) or `none`; `message` is the sentence to show. */
            'guidance' => ['state' => $this->guidance['state'], 'message' => $this->guidance['message']],
            /** @var list<array{slug: string, name: string, address: string|null, maps_query: string, distance_km: float|null, is_requesting_facility: bool, hours_today: string, donation_days_and_hrs: list<array{day: string, is_24h: bool, open: string|null, close: string|null}>, contacts: list<array{kind: string, value: string}>}> The blood banks to give at: the requesting bank first, then nearest first from the donor's home barangay (alphabetical without a pin). Banks only. */
            'donation_locations' => array_map(fn (array $bank): array => [
                'slug' => $bank['slug'],
                'name' => $bank['name'],
                'address' => $bank['address'],
                'maps_query' => $bank['maps_query'],
                'distance_km' => $bank['distance_km'],
                'is_requesting_facility' => $bank['slug'] === $this->requesting_facility_slug,
                'hours_today' => $bank['hours_today'],
                'donation_days_and_hrs' => $bank['donation_days_and_hrs'],
                'contacts' => $bank['contacts'],
            ], $this->locations),
        ];
    }
}
