<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A donor's own general opt-out from OPERATIONAL notifications - R6.2's request
 * matching and R6.3's eligibility reminder alike, because both are ultimately
 * the same appeal to donate (see R6.3 for the shared suppression rule).
 *
 * The row's existence is not the signal; `break_until` running is. A break that
 * has passed is spent, so expiry is read off the timestamp rather than inferred
 * from whether a row was deleted.
 */
class DonorOperationalNotifBreak extends Model
{
    public $timestamps = false;

    protected $table = 'donor_operational_notif_break';

    protected $fillable = [
        'donor_acc_id',
        'break_until',
    ];

    protected function casts(): array
    {
        return [
            'break_until' => 'datetime',
        ];
    }

    public function donorAccount(): BelongsTo
    {
        return $this->belongsTo(DonorAccount::class, 'donor_acc_id');
    }

    public function isRunning(?Carbon $asOf = null): bool
    {
        return $this->break_until->gt($asOf ?? now());
    }
}
