<?php

namespace App\Models;

use App\Enums\RequestUnitAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RequestUnitTimeline extends Model
{
    protected $table = 'request_unit_timeline';

    public $timestamps = false;

    protected $fillable = [
        'blood_request_id',
        'request_unit_id',
        'action',
        'recorded_by',
        'description',
        // R5.2: required (app-enforced) when action = REQUESTER_DECLINED.
        'notes',
        // R7.5: request-unit entries are frequently derived from a backdated
        // blood_unit_timeline event (e.g. a late RETURNED_UNOPENED) and must
        // inherit that real-world time rather than the moment of insertion.
        // Mirrors DonationAttemptTimeline: created_at is DB-defaulted and
        // deliberately not assignable, so the two can never be conflated.
        'occured_at',
    ];

    protected function casts(): array
    {
        return [
            'action' => RequestUnitAction::class,
            'occured_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * B68: a slot's entry names its request without the writer saying so, so every writer of slot entries is unchanged;
     * an entry of the request itself gives blood_request_id.
     */
    protected static function booted(): void
    {
        static::creating(function (self $entry): void {
            if ($entry->blood_request_id === null && $entry->request_unit_id !== null) {
                $entry->blood_request_id = BloodRequestUnit::query()->whereKey($entry->request_unit_id)->value('blood_request_id');
            }
        });
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(BloodRequest::class, 'blood_request_id');
    }

    public function requestUnit(): BelongsTo
    {
        return $this->belongsTo(BloodRequestUnit::class, 'request_unit_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'recorded_by');
    }
}
