<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * R4.2.4, B76: an administrator of the recording blood bank revealed a donation's screening markers. The window is 15
 * minutes, as R7.3's. Immutable once created.
 */
class ScreeningReveal extends Model
{
    /** How long the markers stay shown after a reveal. */
    public const WINDOW_MINUTES = 15;

    protected $table = 'screening_reveals';

    public $timestamps = false;

    protected $fillable = [
        'donation_attempt_id',
        'revealed_by',
        'reason',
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

    public function donationAttempt(): BelongsTo
    {
        return $this->belongsTo(DonationAttempt::class);
    }

    public function revealedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'revealed_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('expires_at', '>=', now());
    }

    /** Whether this administrator has a reveal of this donation's markers still running. */
    public static function isActiveFor(DonationAttempt $attempt, BsfStaffAccount $account): bool
    {
        return static::query()
            ->where('donation_attempt_id', $attempt->getKey())
            ->where('revealed_by', $account->getKey())
            ->active()
            ->exists();
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('ScreeningReveal rows are immutable once created.');
        });

        static::deleting(function (): void {
            throw new LogicException('ScreeningReveal rows are immutable once created.');
        });
    }
}
