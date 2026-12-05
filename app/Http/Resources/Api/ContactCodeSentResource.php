<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * R1.23: what a donor is told after asking for a code. It is the same for every contact, so it says nothing about
 * whether the contact could be added or who holds it: only where the code was said to go and when it stops being good.
 *
 * @mixin stdClass
 */
class ContactCodeSentResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * @param  array{display: string, expires_at: string}  $sent
     */
    public function __construct(array $sent)
    {
        parent::__construct((object) $sent);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var string The contact as the donor typed it, tidied (a mobile number in +63 form). */
            'contact' => $this->display,
            /** @var string When the code stops being good, ISO 8601. A new one can be asked for after it. */
            'expires_at' => $this->expires_at,
        ];
    }
}
