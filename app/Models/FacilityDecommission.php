<?php

namespace App\Models;

use App\Enums\FacilityDecommissionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R3.1: one run of decommissioning a verified facility. The database allows one unfinished run per facility, so a
 * second request cannot start beside it.
 *
 * @property array<string, mixed>|null $totals
 */
class FacilityDecommission extends Model
{
    protected $table = 'facility_decommissions';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => FacilityDecommissionStatus::class,
            'totals' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function bsfVerified(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'bsf_verified_id');
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(AppAdminAccount::class, 'started_by');
    }

    /** @param  Builder<self>  $query */
    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->whereIn('status', [FacilityDecommissionStatus::Running->value, FacilityDecommissionStatus::Failed->value]);
    }

    /** The facility's run that is not finished, if there is one. */
    public static function unfinishedFor(BsfVerified|int $facility): ?self
    {
        return self::query()
            ->unfinished()
            ->where('bsf_verified_id', $facility instanceof BsfVerified ? $facility->getKey() : $facility)
            ->first();
    }
}
