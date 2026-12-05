<?php

namespace App\Models;

use App\Models\Concerns\HasSharedDisplayName;
use App\Support\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BsfUnverified extends Model
{
    use HasSharedDisplayName;

    protected $table = 'bsf_unverified';

    public $timestamps = false;

    protected $fillable = [
        'bsf_id',
        'display_name',
        'created_by',
        'created_by_bsf_verified_id',
        'promoted_to_bsf_verified_id',
        'promoted_at',
        'promoted_by',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $unverified): void {
            $unverified->created_by ??= CurrentUser::id();
            $unverified->created_at ??= now();
        });

        static::deleted(function (self $unverified): void {
            $unverified->bsf()->delete();
        });
    }

    public function bsf(): BelongsTo
    {
        return $this->belongsTo(BloodServiceFacility::class, 'bsf_id');
    }

    /**
     * A placeholder that has since been verified keeps its row (requests made on
     * its behalf point at it) but is no longer an unverified facility.
     */
    public function isPromoted(): bool
    {
        return $this->promoted_to_bsf_verified_id !== null;
    }

    /** The verified facility this one was verified as. A different facility: this one is frozen. */
    public function promotedTo(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'promoted_to_bsf_verified_id');
    }

    /** @param  Builder<BsfUnverified>  $query */
    public function scopeNotPromoted($query): void
    {
        $query->whereNull('bsf_unverified.promoted_to_bsf_verified_id');
    }

    /** The verified facility whose staff registered it, when known. */
    public function createdByFacility(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'created_by_bsf_verified_id');
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->bsf?->full_name);
    }
}
