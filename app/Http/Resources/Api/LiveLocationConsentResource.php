<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * The answer to turning live location sharing on or off (R2.4): the choice now in force and a sentence for it. Nothing
 * about where the donor is or when it was shared (owner, 2026-11-07).
 *
 * @mixin stdClass
 */
class LiveLocationConsentResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(bool $consented)
    {
        parent::__construct((object) ['consented' => $consented]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var bool */
            'live_location_consented' => $this->consented,
            /** @var string */
            'message' => $this->consented ? 'Live-location consent saved.' : 'Live location sharing withdrawn.',
        ];
    }
}
