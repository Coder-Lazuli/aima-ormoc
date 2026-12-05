<?php

namespace App\Models;

use App\Enums\BloodComponent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R5.4 — a facility's own scarcity settings that are not per combination: whether
 * the exact count is shown above the threshold, and, per component, whether the
 * public tier raises scarcity alerts for it at all.
 */
class BsfScarcitySetting extends Model
{
    public const CREATED_AT = null;

    protected $fillable = [
        'bsf_verified_id',
        'is_quantity_public_view',
        'public_alerts_whole_blood',
        'public_alerts_packed_rbc',
        'public_alerts_platelets',
        'public_alerts_fresh_frozen_plasma',
        'updated_by',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'is_quantity_public_view' => 'boolean',
            'public_alerts_whole_blood' => 'boolean',
            'public_alerts_packed_rbc' => 'boolean',
            'public_alerts_platelets' => 'boolean',
            'public_alerts_fresh_frozen_plasma' => 'boolean',
            'updated_at' => 'datetime',
        ];
    }

    public function bsfVerified(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'bsf_verified_id');
    }

    public static function alertsColumn(BloodComponent|string $component): string
    {
        $value = $component instanceof BloodComponent ? $component->value : $component;

        return 'public_alerts_'.strtolower($value);
    }

    public function alertsEnabledFor(BloodComponent|string $component): bool
    {
        return (bool) $this->getAttribute(self::alertsColumn($component));
    }
}
