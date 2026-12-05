<?php

namespace App\Http\Resources\Api;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A completed sign-in: the device-bound token and the donor (R1.6).
 *
 * @mixin User
 */
class AuthSessionResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(User $user, private readonly string $accessToken)
    {
        parent::__construct($user);
    }

    /**
     * Signs the donor in on this device: a token bound to it (R1.13), for the sign-in and for finishing a password reset.
     */
    public static function issueFor(User $user, string $deviceId): self
    {
        $newToken = $user->createToken('donor-mobile-session');
        $newToken->accessToken->forceFill(['device_id' => $deviceId])->save();

        return new self($user, $newToken->plainTextToken);
    }

    /**
     * @return array{access_token: string, token_type: 'Bearer', user: DonorUserResource}
     */
    public function toArray(Request $request): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => 'Bearer',
            'user' => new DonorUserResource($this->resource),
        ];
    }
}
