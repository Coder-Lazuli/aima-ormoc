<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class AppAdminAccount extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'user_id',
        'suspended',
        'created_by',
        'created_at',
        'updated_by',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'string',
            'suspended' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $account): void {
            $account->id ??= (string) Str::uuid();

            $actorAccountId = auth()->user()?->appAdminAccount?->id;
            $account->created_by ??= $actorAccountId;
            $account->updated_by ??= $actorAccountId ?? $account->id;
        });

        static::updating(function (self $account): void {
            $account->updated_by = auth()->user()?->appAdminAccount?->id ?? $account->updated_by ?? $account->id;
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(self::class, 'created_by');
    }
}
