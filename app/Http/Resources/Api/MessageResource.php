<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * A plain sentence for the person: what happened, or what to do next. Display text, so the contract is a string.
 *
 * @mixin stdClass
 */
class MessageResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(string $message)
    {
        parent::__construct((object) ['message' => $message]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string */
            'message' => $this->message,
        ];
    }
}
