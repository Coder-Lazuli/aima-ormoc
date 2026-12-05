<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CityMunicipalityRegistered extends Model
{
    protected $table = 'citiesmunicipalities_registered';

    public const UPDATED_AT = null;

    protected $fillable = ['province_id', 'name', 'created_at'];

    public function province(): BelongsTo
    {
        return $this->belongsTo(ProvinceRegistered::class, 'province_id');
    }

    public function barangays(): HasMany
    {
        return $this->hasMany(BarangayRegistered::class, 'citymunicipality_id');
    }
}
