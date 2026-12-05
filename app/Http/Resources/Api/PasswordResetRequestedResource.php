<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * R1.9: the answer to asking for a new password: what to do next, and how the donor will get it. The same whether or
 * not an account matched, so it says nothing about who has an account. The app is always sent a code (texted to a
 * mobile number, emailed to an address) to type in the app; `link` is kept for a client that is sent a link to open.
 *
 * @mixin stdClass
 */
class PasswordResetRequestedResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(string $message, string $method)
    {
        parent::__construct((object) ['message' => $message, 'method' => $method]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string */
            'message' => $this->message,
            /** `code` when a 6-digit code was texted to a mobile number or emailed to an address (enter it in the app); `link` when a link was emailed (open it in a browser). */
            'method' => $this->method,
        ];
    }
}
