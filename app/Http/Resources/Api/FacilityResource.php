<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * A blood service facility as the public pages publish it (R5.4, R3.1, R3.7), from `PublicFacilityRead`: its kind and
 * whether it takes donations, its address and a map target, its hours, its verified public contacts and the live
 * scarcity rows `ScarcityLabel` decides. No unit, donor or inventory figure is in it beyond what a row says. All
 * wording is display text, so it is a plain string in the contract.
 *
 * @mixin stdClass
 */
class FacilityResource extends JsonResource
{
    public static $wrap = 'data';

    /** @param  array<string, mixed>  $facility  A `PublicFacilityRead` card and detail, merged. */
    public function __construct(array $facility)
    {
        parent::__construct((object) $facility);
    }

    /**
     * @return array{slug: string, name: string, logo_url: ?string, initials: string, kind: string, accepts_donations: bool, address: ?string, maps_query: string, hours_today: string, work_days_and_hrs: list<array{day: string, is_24h: bool, open: ?string, close: ?string}>, donation_days_and_hrs: list<array{day: string, is_24h: bool, open: ?string, close: ?string}>, contacts: list<array{kind: string, value: string}>, scarcity: list<array{label: string, text: string, critical: bool, alert: bool}>}
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string */
            'slug' => $this->slug,
            /** @var string */
            'name' => $this->name,
            /** @var string|null The facility's uploaded logo URL, or null when it has no logo. */
            'logo_url' => $this->logo_url,
            /** @var string Up to two capitals from the facility's name, to draw when it has no logo or the file will not load. */
            'initials' => $this->initials,
            /** @var string `Blood bank` or `Blood station`. */
            'kind' => $this->kind,
            /** @var bool False for a blood station, which does not collect donations. */
            'accepts_donations' => $this->accepts_donations,
            /** @var string|null */
            'address' => $this->address,
            /** @var string The facility's coordinates (`lat,lng`) or its address: the target for the phone's maps app. */
            'maps_query' => $this->maps_query,
            /** @var string Today's published hours, for example `8:00 AM – 4:00 PM`. */
            'hours_today' => $this->hours_today,
            /** @var list<array{day: string, is_24h: bool, open: string|null, close: string|null}> The facility's weekly working hours. */
            'work_days_and_hrs' => $this->work_days_and_hrs,
            /** @var list<array{day: string, is_24h: bool, open: string|null, close: string|null}> The weekly hours it takes donations; empty for a station. */
            'donation_days_and_hrs' => $this->donation_days_and_hrs,
            /** @var list<array{kind: string, value: string}> Verified email addresses and phone numbers only. */
            'contacts' => $this->contacts,
            /** @var list<array{label: string, text: string, critical: bool, alert: bool}> Only the combinations with something to say; `alert` is false for stock shown as stock. */
            'scarcity' => $this->scarcity,
        ];
    }
}
