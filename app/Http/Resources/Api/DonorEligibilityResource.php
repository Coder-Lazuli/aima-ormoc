<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * The donor's eligibility in full (R4.3, R6.3), as the web's Eligibility page shows it. The home says only Eligible or
 * Not Eligible; the details live here. Built from `DonorSelfServiceRead::eligibilityDetails`, passed as an object.
 *
 * @mixin stdClass
 */
class DonorEligibilityResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string `first_donation`, `waiting` (until `eligible_date`), `eligible`, `deferred`, or `age_limit` (past the oldest age to donate, R4.1), as the donor panel names it. */
            'status' => $this->status,
            /** @var string The web Eligibility page's own sentence for the state, for example `Ready for screening`. */
            'summary' => $this->summary,
            /** @var string|null The first day the donor may give again; null when no date applies. */
            'eligible_date' => $this->eligible_date,
            /** @var string Display text for the kind of deferral, `None` when there is none. */
            'deferral' => $this->deferral,
            /** @var string|null `TEMPORARY`, `INDEFINITE` or `PERMANENT`; null when there is no deferral. */
            'deferral_status' => $this->deferral_status,
            /** @var string|null When a temporary deferral ends. */
            'deferred_until' => $this->deferred_until,
            /** @var bool True once a temporary deferral's date has come. */
            'deferral_ended' => $this->deferral_ended,
            /** @var string|null The blood bank that recorded the deferral, so the donor knows whom to ask. */
            'deferral_facility' => $this->deferral_facility,
            /** @var int|null Whole days since the last completed donation. */
            'days_since_donation' => $this->days_since_donation,
            /** @var array{title: string, site_name: string, message: string}|null The visit-underway callout the Eligibility page shows; null when there is none. */
            'visit' => $this->visit,
            /** @var array{title: string, requests: int, drives: int, message: string}|null The "You can help" callout: matching requests and upcoming drives. Null unless the donor is eligible with no visit underway and there is something to offer. */
            'suggestions' => $this->suggestions,
            /** @var bool Whether the Eligibility page offers the donation locations: the donor is not eligible yet and has no visit underway. */
            'show_donation_locations' => $this->show_donation_locations,
            /** @var list<array{title: string, text: string}> The "About eligibility" help, general information; staff screening decides. */
            'help' => $this->help,
        ];
    }
}
