<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BarangayRegistered extends Model
{
    protected $table = 'barangays_registered';

    public const UPDATED_AT = null;

    protected $fillable = ['citymunicipality_id', 'name', 'latitude', 'longitude', 'created_at'];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    public function cityMunicipality(): BelongsTo
    {
        return $this->belongsTo(CityMunicipalityRegistered::class, 'citymunicipality_id');
    }
}
