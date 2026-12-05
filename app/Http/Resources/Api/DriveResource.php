<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * A blood drive as the donor sees it (R5.3), projected by the same reader as the donor panel
 * (`DonorDriveRead`): the schedule, venue, host and accepted partners, and the donor's own willingness with whether
 * they can vote and, if not, why. There is no headcount and no other donor's vote (R5.3-EX17), and nothing from the
 * drive's timeline. Wording is display text, so it is a plain string.
 *
 * @mixin stdClass
 */
class DriveResource extends JsonResource
{
    public static $wrap = 'data';

    /** @param  array<string, mixed>  $drive  A `DonorDriveRead` view. */
    public function __construct(array $drive)
    {
        parent::__construct((object) $drive);
    }

    /**
     * @return array{id: int, venue_name: string, complete_address: string, maps_query: string, starts_at: string, ends_at: string, posted_at: string, host_name: string, host_logo_url: ?string, host_initials: string, banner_url: ?string, partners: list<string>, organization_partners: list<string>, phase: string, willing: bool, can_vote: bool, vote_blocked_reason: ?string, share_url: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var int */
            'id' => $this->id,
            /** @var string */
            'venue_name' => $this->venue_name,
            /** @var string */
            'complete_address' => $this->complete_address,
            /** @var string The venue's coordinates (`lat,lng`) or its address: the target for the phone's maps app. */
            'maps_query' => $this->maps_query,
            /** @var string */
            'starts_at' => $this->starts_at_iso,
            /** @var string */
            'ends_at' => $this->ends_at_iso,
            /** @var string When the drive was announced. */
            'posted_at' => $this->posted_at_iso,
            /** @var string The hosting facility. */
            'host_name' => $this->host_name,
            /** @var string|null The hosting facility's uploaded logo URL, or null when none is available. */
            'host_logo_url' => $this->host_logo_url,
            /** @var string Up to two capitals from the host's name, to draw when it has no logo or the file will not load. */
            'host_initials' => $this->host_initials,
            /** @var string|null The drive's cover photo URL, or null when the host added none. */
            'banner_url' => $this->banner_url,
            /** @var list<string> Partner facilities that accepted. */
            'partners' => $this->partners,
            /** @var list<string> Named organizations, no account. */
            'organization_partners' => $this->organization_partners,
            /** @var string `Upcoming` or `Ongoing`; a finished drive is not listed. */
            'phase' => $this->phase,
            /** @var bool Whether this donor is on the list for the drive. */
            'willing' => $this->willing,
            /** @var bool Whether this donor can mark themselves willing now. */
            'can_vote' => $this->can_vote,
            /** @var string|null Why not, in words for the donor, when they cannot vote. */
            'vote_blocked_reason' => $this->vote_blocked_reason,
            /** @var string|null Facebook's share dialog with the public drive URL in its `u` parameter. Null when the host is inactive. */
            'share_url' => $this->share['facebookUrl'] ?? null,
        ];
    }
}
