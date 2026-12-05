<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DonorClaimedContact extends Model
{
    public const CREATED_AT = null;

    protected $fillable = [
        'contact_id',
        'donor_id',
        'claimed_on',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'claimed_on' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }
}
