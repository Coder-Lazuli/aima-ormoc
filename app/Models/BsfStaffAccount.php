<?php

namespace App\Models;

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use Database\Factories\BsfStaffAccountFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BsfStaffAccount extends Model
{
    /** @use HasFactory<BsfStaffAccountFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'user_id',
        'bsf_verified_id',
        'role',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bsfVerified(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'bsf_verified_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->where('suspended', false)
            ->whereHas('bsfVerified', function (Builder $query): void {
                $query->where('status', BsfStatus::Active);
            });
    }

    /**
     * The in-memory twin of scopeActive(): is this account allowed to act at
     * all, as opposed to a query filter over many rows.
     *
     * Both forms have to answer the same question, and every authorization
     * gate in the facility domain needs the single-row answer - blood unit
     * custody (R4.2), blood request visibility (R5.1), and R5.3's drive
     * mutations. Keeping one definition here is what stops those gates from
     * drifting apart on the "suspended account, or facility no longer
     * ACTIVE" case.
     */
    public function isActive(): bool
    {
        return ! $this->suspended
            && $this->bsf_verified_id !== null
            && $this->bsfVerified?->status === BsfStatus::Active;
    }

    public function scopeForFacility(Builder $query, int|string $bsfVerifiedId): Builder
    {
        return $query->where('bsf_verified_id', $bsfVerifiedId);
    }

    /**
     * D1: may this actor perform a bank-only action, i.e. one on the collection
     * side - record an attempt stage, run the collection decision, complete
     * collection, defer a donor, or change a donation's target. Also gates the
     * donor-side surfaces: the R4.4 directory, R1.1 walk-in intake, R8.1's donor
     * landing page, and every R4.1 attempt ability.
     *
     * Not the whole bank-vs-station axis. R4.2's unit lifecycle is deliberately
     * NOT gated here - a station holds and crossmatches stock it did not
     * collect, so `BloodUnitCustody` uses custody instead. See decisions.md,
     * "Consolidated: facility kind".
     */
    public function canPerformBankOnlyActions(): bool
    {
        return $this->bsfVerified?->kind === BsfKind::BloodBank;
    }
}
