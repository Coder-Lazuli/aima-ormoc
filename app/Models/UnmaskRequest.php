<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class UnmaskRequest extends Model
{
    protected $table = 'unmask_requests';

    public $timestamps = false;

    protected $fillable = [
        'audit_id',
        'requested_by',
        'justification',
        'requested_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function audit(): BelongsTo
    {
        return $this->belongsTo(Audit::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(AppAdminAccount::class, 'requested_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('expires_at', '>=', now());
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('UnmaskRequest rows are immutable once created.');
        });

        static::deleting(function (): void {
            throw new LogicException('UnmaskRequest rows are immutable once created.');
        });
    }
}
