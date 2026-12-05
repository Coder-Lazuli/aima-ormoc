<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single-use account link (R1.17), or the 6-digit code a mobile number gets instead, only
 * when the person asks for it. The plain token never reaches this table: `token_hash` is its
 * SHA-256, and for a code it is a random value no link carries, since `code_hash` holds the code.
 */
class AccountToken extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'contact_id',
        'token_hash',
        'code_hash',
        'failed_attempts',
        'expires_at',
        'used_at',
        'created_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public static function hash(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** A code for a mobile number, as against a link: it can be completed only by typing the code. */
    public function isCode(): bool
    {
        return $this->code_hash !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isUsed(): bool
    {
        return $this->used_at !== null;
    }
}
