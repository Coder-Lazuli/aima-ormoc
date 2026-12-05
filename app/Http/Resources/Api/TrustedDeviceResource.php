<?php

namespace App\Http\Resources\Api;

use App\Models\UserTrustedDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the donor's own trusted devices (R1.13). The device the request comes from is marked, so the app can offer
 * no Revoke button on it.
 *
 * @mixin UserTrustedDevice
 */
class TrustedDeviceResource extends JsonResource
{
    /**
     * @return array{id: string, label: string, platform: ?string, is_current_device: bool, last_used: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->device_id,
            'label' => $this->label ?? 'Mobile Device',
            'platform' => $this->platform,
            'is_current_device' => $this->device_id === $request->header('X-Device-Id'),
            'last_used' => $this->last_logged_in_at?->toIso8601String(),
        ];
    }
}
