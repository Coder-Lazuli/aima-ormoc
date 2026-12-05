<?php

namespace App\Models;

use App\Enums\ContactKind;
use Database\Factories\BsfContactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R3.7: a contact a verified facility shows to the public. A row exists only once
 * its holder proved it with a code, so `verified_at` is always set. It is never
 * updated, only added and deleted; the `otp` columns of the table stay unused
 * because the pending code is held in the page state, not in a row.
 */
class BsfContact extends Model
{
    /** @use HasFactory<BsfContactFactory> */
    use HasFactory;

    protected $table = 'bsf_contacts';

    public $timestamps = false;

    protected $fillable = [
        'bsf_verified_id',
        'contact',
        'kind',
        'verified_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ContactKind::class,
            'verified_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'bsf_verified_id');
    }
}
