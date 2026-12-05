<?php

namespace App\Models;

use App\Enums\DerivationType;
use App\Enums\ScreeningMarker;
use App\Enums\ScreeningResult;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * R7.4: a unit as a facility held it, written when the facility handed it to a courier. This is all a
 * facility sees of a unit that has left, together with its own timeline entries. It is never labelled
 * as a copy and never updated: whether the unit has since come back, or where it went, is not the
 * former holder's to learn from it.
 *
 * Only what the facility itself held is kept. The donor is not (see BloodUnitDonation).
 */
class BloodUnitCustodySnapshot extends Model
{
    protected $table = 'blood_unit_custody_snapshots';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'released_at' => 'datetime',
            'derivation_type' => DerivationType::class,
            'collection' => 'datetime',
            'expiration' => 'datetime',
            'final_screened_at' => 'datetime',
            'created_at' => 'datetime',
            'max_approx_volume_ml' => 'integer',
            'current_approx_volume_ml' => 'integer',
            'malaria' => 'boolean',
            'syphilis_tpha' => 'boolean',
            'hbsag' => 'boolean',
            'hiv_ag_ab' => 'boolean',
            'anti_hcv' => 'boolean',
        ];
    }

    /** The unit as it is right now, which is held by this facility: just before it is handed over. */
    public static function capture(BloodUnit $unit, CarbonInterface $at): self
    {
        return self::create([
            'blood_id' => $unit->serial_number,
            'bsf_verified_id' => $unit->kept_by_verified_bsf,
            'released_at' => $at,
            'parent_id' => $unit->parent_id,
            'derivation_type' => $unit->derivation_type,
            'type' => $unit->type,
            'rh_factor' => $unit->rh_factor,
            'component' => $unit->component,
            'anticoagulant' => $unit->anticoagulant,
            'additive_solution' => $unit->additive_solution,
            'collection' => $unit->collection,
            'expiration' => $unit->expiration,
            'max_approx_volume_ml' => $unit->max_approx_volume_ml,
            'current_approx_volume_ml' => $unit->current_approx_volume_ml,
            'min_temp_c' => $unit->min_temp_c,
            'max_temp_c' => $unit->max_temp_c,
            'external_serial_number' => $unit->external_serial_number,
            'external_din' => $unit->external_din,
            'external_product_code' => $unit->external_product_code,
            'source_bsf_id' => $unit->source_bsf_id,
            'status' => $unit->status->value,
            'malaria' => $unit->malaria,
            'syphilis_tpha' => $unit->syphilis_tpha,
            'hbsag' => $unit->hbsag,
            'hiv_ag_ab' => $unit->hiv_ag_ab,
            'anti_hcv' => $unit->anti_hcv,
            'final_screened_by' => $unit->final_screened_by,
            'final_screened_at' => $unit->final_screened_at,
        ]);
    }

    /** R4.2.4, B76: passed or failed as the facility had it, or null if it had not been screened. The markers are not shown. */
    public function screeningResult(): ?ScreeningResult
    {
        return ScreeningResult::of($this->final_screened_at, $this->only(array_column(ScreeningMarker::cases(), 'value')));
    }

    /**
     * One row per unit for a facility: its latest hand-off. Used by the Transferred tab; the earlier
     * ones only mark where the facility's custody had a gap.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeLatestPerUnit(Builder $query): Builder
    {
        return $query->whereIn('id', self::query()
            ->selectRaw('MAX(id)')
            ->groupBy('blood_id', 'bsf_verified_id'));
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(BloodUnit::class, 'blood_id', 'serial_number');
    }

    public function sourceBsf(): BelongsTo
    {
        return $this->belongsTo(BloodServiceFacility::class, 'source_bsf_id');
    }

    /** This facility's own entries for the unit, from the periods it held it (R7.4). */
    public function timeline(): HasMany
    {
        return $this->hasMany(BloodUnitTimeline::class, 'blood_id', 'blood_id');
    }
}
