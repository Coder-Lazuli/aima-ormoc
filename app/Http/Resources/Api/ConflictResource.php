<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * A 409: what the donor asked for cannot be done because their record changed elsewhere meanwhile (OCC), or cannot
 * change this way. The message is display text, so the contract is a plain string.
 *
 * @mixin stdClass
 */
class ConflictResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(string $message)
    {
        parent::__construct((object) ['message' => $message]);
    }

    /**
     * @return array{message: string}
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string */
            'message' => $this->message,
        ];
    }
}
