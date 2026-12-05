<?php

namespace App\Models;

use App\Enums\BloodComponent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R5.4 — one facility's scarcity configuration for a single
 * (type, rh_factor, component) combination.
 *
 * Rows are auto-provisioned 32-per-facility at verification (R3.1), so a
 * facility always has a row to read even before anyone configures anything.
 * Only `threshold` is ever written afterwards, and only by an
 * ADMINISTRATOR-role account at that facility.
 */
class BsfScarcityThreshold extends Model
{
    /**
     * The table has no created_at: a provisioned row's only meaningful
     * timestamp is when it was last configured.
     */
    public const CREATED_AT = null;

    protected $fillable = [
        'bsf_verified_id',
        'type',
        'rh_factor',
        'component',
        'threshold',
        'updated_by',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'component' => BloodComponent::class,
            'threshold' => 'integer',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Named for Filament's panel-level `ownershipRelationship`, so the default
     * tenancy scoping confines the config list to the signed-in facility.
     */
    public function bsfVerified(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'bsf_verified_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'updated_by');
    }

    /**
     * The combination this row governs, as a stable lookup key. The static
     * builder beside it is the single definition of the format, so a count and
     * its threshold row are always joined by the same string.
     */
    public function combinationKey(): string
    {
        return self::combinationKeyFor(
            (string) $this->type,
            (string) $this->rh_factor,
            // component is cast to the enum, so the backing value is what the
            // key has to carry — the same string the count query reads.
            $this->component instanceof BloodComponent
                ? $this->component->value
                : (string) $this->component,
        );
    }

    public static function combinationKeyFor(string $type, string $rhFactor, string $component): string
    {
        return "{$type}|{$rhFactor}|{$component}";
    }

    /** Human-readable form of the combination, for the config list. */
    public function combinationLabel(): string
    {
        return self::combinationLabelFor(
            $this->type,
            $this->rh_factor,
            $this->component instanceof BloodComponent ? $this->component->value : (string) $this->component,
        );
    }

    /**
     * The same label, from the three parts, for callers holding only a
     * combination key rather than a row.
     *
     * Sits beside {@see combinationKeyFor()} so that splitting a key and
     * describing it are two steps of one format declared in one place, rather
     * than a `explode()` in a reader paired with a format string elsewhere.
     */
    public static function combinationLabelFor(string $type, string $rhFactor, string $component): string
    {
        return sprintf(
            '%s %s — %s',
            $type,
            $rhFactor === 'POSITIVE' ? '+' : '-',
            BloodComponent::tryFrom($component)?->getLabel() ?? $component,
        );
    }
}
