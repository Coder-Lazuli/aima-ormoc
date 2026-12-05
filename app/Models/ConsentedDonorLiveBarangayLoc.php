<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A barangay shared with a consented donor account at a point in time.
 *
 * Owned by a live-tracking consent row and cascade-deleted with it when the
 * donor withdraws consent (R2.4).
 */
class ConsentedDonorLiveBarangayLoc extends Model
{
    protected $table = 'consented_donor_live_barangay_locs';

    protected $fillable = [
        'consented_donor_acc_id',
        'live_barangay_id',
    ];

    public function consent(): BelongsTo
    {
        return $this->belongsTo(ConsentedLivetrackingDonorAcc::class, 'consented_donor_acc_id');
    }

    public function liveBarangay(): BelongsTo
    {
        return $this->belongsTo(BarangayRegistered::class, 'live_barangay_id');
    }
}
