<?php

namespace App\Models;

use App\Support\CurrentUser;
use App\Support\FacilityNameKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BloodServiceFacility extends Model
{
    protected $table = 'blood_service_facilities';

    protected $fillable = [
        'full_name',
        'display_name',
        'created_by',
        'created_at',
        'updated_by',
        'updated_at',
        'version',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $facility): void {
            // A facility created with only its full name is shown under it.
            $facility->display_name ??= $facility->full_name;

            // The keys follow the names, and only when a name is written. A
            // frozen unverified facility has released its keys; saving it for
            // some other reason must not claim the name back.
            if (! $facility->exists || $facility->isDirty(['full_name', 'display_name'])) {
                $facility->name_key = FacilityNameKey::for((string) $facility->display_name);
                $facility->full_name_key = FacilityNameKey::for((string) $facility->full_name);
            }
        });

        static::creating(function (self $facility): void {
            $facility->created_by ??= CurrentUser::id();
            $facility->updated_by ??= CurrentUser::id();
            $facility->version ??= 1;
        });

        static::updating(function (self $facility): void {
            $facility->updated_by = CurrentUser::id();
        });
    }

    public function verified(): HasOne
    {
        return $this->hasOne(BsfVerified::class, 'bsf_id');
    }

    public function unverified(): HasOne
    {
        return $this->hasOne(BsfUnverified::class, 'bsf_id');
    }
}
