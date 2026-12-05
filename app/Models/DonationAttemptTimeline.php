<?php

namespace App\Models;

use App\Enums\DonationAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DonationAttemptTimeline extends Model
{
    protected $table = 'donation_attempt_timeline';

    public $timestamps = false;

    protected $fillable = [
        'donation_attempt_id',
        'action',
        'details',
        'deferral_timeline_voided_at',
        'deferral_timeline_voided_by',
        'deferral_lift_reason',
        'recorded_by',
        'occured_at',
    ];

    protected function casts(): array
    {
        return [
            'action' => DonationAction::class,
            'details' => 'array',
            'deferral_timeline_voided_at' => 'datetime',
            'occured_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $timeline): void {
            $timeline->forceFill([
                'description' => $timeline->action->getLabel(),
            ]);
        });
    }

    public function donationAttempt(): BelongsTo
    {
        return $this->belongsTo(DonationAttempt::class);
    }

    /**
     * R4.2.4 — lifting a deferral voids the original DEFERRED entry rather
     * than deleting it, so the timeline keeps the historical fact and appends
     * the DEFERRAL_LIFTED entry beside it.
     */
    public function isVoided(): bool
    {
        return $this->deferral_timeline_voided_at !== null;
    }

    /**
     * The card headline. `description` is already the action label (set in
     * booted()), so this only exists to name the source explicitly and to
     * give the timeline a single field to bind its title to.
     */
    public function titleLabel(): string
    {
        return $this->action->getLabel();
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'recorded_by');
    }

    public function deferralTimelineVoidedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'deferral_timeline_voided_by');
    }
}
