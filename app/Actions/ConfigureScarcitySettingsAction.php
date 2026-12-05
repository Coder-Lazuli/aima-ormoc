<?php

namespace App\Actions;

use App\Enums\BloodComponent;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Models\BsfScarcitySetting;
use App\Models\BsfStaffAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R5.4 / R8.1 — a facility's own public-facing scarcity settings:
 *
 *  - `is_quantity_public_view`: show the exact count above the threshold.
 *  - public alerts, per component: whether the public tier raises scarcity
 *    alerts for it. A blood station that does not carry a component turns them
 *    off so it is not announced as a stockout. A blood bank always carries all
 *    four, so it may not.
 *
 * ADMINISTRATOR-only, like the thresholds. No audit entry (see
 * {@see ConfigureScarcityThresholdsAction}).
 */
class ConfigureScarcitySettingsAction
{
    /**
     * @param  array{is_quantity_public_view?: bool, public_alerts?: array<string, bool>}  $data  public_alerts is keyed by component value
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(array $data, BsfStaffAccount $actor): BsfScarcitySetting
    {
        $actor->loadMissing('bsfVerified');

        if (! $actor->isActive() || $actor->role !== BsfStaffRole::Administrator->value) {
            throw new AuthorizationException(
                'Only an administrator of this facility can configure its scarcity settings.'
            );
        }

        $changes = [];

        if (array_key_exists('is_quantity_public_view', $data)) {
            $changes['is_quantity_public_view'] = (bool) $data['is_quantity_public_view'];
        }

        foreach ($data['public_alerts'] ?? [] as $component => $enabled) {
            $case = BloodComponent::tryFrom((string) $component);

            if ($case === null) {
                throw ValidationException::withMessages(['public_alerts' => "Unknown component {$component}."]);
            }

            if (! $enabled && $actor->bsfVerified->kind === BsfKind::BloodBank) {
                throw ValidationException::withMessages([
                    'public_alerts' => 'A blood bank carries every component, so its public alerts cannot be turned off.',
                ]);
            }

            $changes[BsfScarcitySetting::alertsColumn($case)] = (bool) $enabled;
        }

        return DB::transaction(function () use ($actor, $changes): BsfScarcitySetting {
            $setting = BsfScarcitySetting::query()
                ->where('bsf_verified_id', $actor->bsf_verified_id)
                ->lockForUpdate()
                ->first()
                ?? BsfScarcitySetting::create(['bsf_verified_id' => $actor->bsf_verified_id, 'updated_at' => now()]);

            $setting->update([
                ...$changes,
                'updated_by' => $actor->getKey(),
                'updated_at' => now(),
            ]);

            return $setting->refresh();
        });
    }
}
