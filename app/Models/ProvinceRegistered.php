<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProvinceRegistered extends Model
{
    protected $table = 'provinces_registered';

    public const UPDATED_AT = null;

    protected $fillable = ['name', 'created_at'];

    public function citiesMunicipalities(): HasMany
    {
        return $this->hasMany(CityMunicipalityRegistered::class, 'province_id');
    }
}
