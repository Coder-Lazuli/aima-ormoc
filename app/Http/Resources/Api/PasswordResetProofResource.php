<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * R1.9: the code was right. The `proof` is what the last step needs to set the new password.
 *
 * @mixin stdClass
 */
class PasswordResetProofResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(string $proof)
    {
        parent::__construct((object) ['proof' => $proof]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** A sealed, short-lived note that this code was entered right; send it with the new password. It dies with the code (15 minutes), when it is used or when a new code is asked for. */
            'proof' => $this->proof,
        ];
    }
}
