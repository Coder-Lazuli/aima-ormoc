<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * Sign-in is not finished: a code was sent and must come back with this temporary token (R1.6, R1.7).
 *
 * @mixin stdClass
 */
class LoginChallengeResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(string $tempToken)
    {
        parent::__construct((object) ['temp_token' => $tempToken]);
    }

    /**
     * @return array{challenge_required: bool, otp_reason: string, temp_token: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'challenge_required' => true,
            // Scramble would document the literal as a one-value enum, which the app's generated client then
            // rejects the day a second reason exists. It is display text, so the contract says plain string (it
            // reports the annotation as redundant, wrongly).
            /** @var string Why the code is asked for. Display text. */
            'otp_reason' => 'Verify this device to continue.',
            'temp_token' => $this->temp_token,
        ];
    }
}
