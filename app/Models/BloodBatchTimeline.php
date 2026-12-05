<?php

namespace App\Models;

use App\Enums\BloodBatchAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R4.2.10, R7.5: an event of the batch itself (created, units added, dispatched, returned, closed, cancelled). What
 * happened to a unit in it is the unit's own entry (BloodUnitTimeline) carrying the batch id.
 */
class BloodBatchTimeline extends Model
{
    protected $table = 'blood_batch_timeline';

    public $timestamps = false;

    protected $fillable = [
        'blood_batch_id',
        'action',
        'recorded_by',
        'description',
        'notes',
        'details',
        // Like the other timelines: created_at is DB-defaulted and not assignable, so the two cannot be conflated.
        'occured_at',
    ];

    protected function casts(): array
    {
        return [
            'action' => BloodBatchAction::class,
            'details' => 'array',
            'occured_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(BloodBatch::class, 'blood_batch_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'recorded_by');
    }
}
