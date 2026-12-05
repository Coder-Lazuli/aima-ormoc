<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LoginOtpChallenge extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'contact_id',
        'device_id',
        'otp',
        'otp_expiry',
        'resend_count',
        'failed_attempts',
        'created_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'otp_expiry' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
