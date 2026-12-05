<?php

namespace App\Models;

use App\Enums\RequestUnitStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BloodRequestUnit extends Model
{
    protected $table = 'blood_request_units';

    protected $fillable = [
        'blood_request_id',
        'component',
        'status',
        'handling_bsf_verified_id',
        'created_at',
        'updated_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'status' => RequestUnitStatus::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(BloodRequest::class, 'blood_request_id');
    }

    public function handlingBsf(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'handling_bsf_verified_id');
    }

    public function timeline(): HasMany
    {
        return $this->hasMany(RequestUnitTimeline::class, 'request_unit_id');
    }

    public function assignedBloodUnit(): HasOne
    {
        return $this->hasOne(BloodUnit::class, 'request_unit_id');
    }

    /**
     * R5.2: a slot is only "open" for a new match while PENDING. From the
     * moment a unit is linked it moves to SCREENING_UNIT and can no longer
     * accept a competing unit. Drives the R4.2.1 collection decision and the
     * R7.4 public/donor aggregate card.
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', RequestUnitStatus::Pending);
    }
}
