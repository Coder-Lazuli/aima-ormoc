<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * Whether the donor's live location sharing is on (R2.4). Sharing is a plain toggle (owner, 2026-11-07): the answer never
 * says where the donor is or when it was shared, and only the nearest barangay is kept (R2.8), by the server.
 *
 * @mixin stdClass
 */
class LocationSharingResource extends JsonResource
{
    public static $wrap = 'data';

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
            'consented' => $this->consented,
        ];
    }
}
