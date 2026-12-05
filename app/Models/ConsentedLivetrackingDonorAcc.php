<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A donor account's (still-active) live location tracking consent.
 *
 * The row's presence is the consent: there is no status column, so consent is
 * withdrawn by hard-deleting this row (R2.4), which cascade-deletes the
 * per-barangay location rows it owns.
 */
class ConsentedLivetrackingDonorAcc extends Model
{
    protected $table = 'consented_livetracking_donor_accs';

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    protected $fillable = [
        'donor_acc_id',
        'consented_at',
    ];

    protected function casts(): array
    {
        return [
            'consented_at' => 'datetime',
        ];
    }

    public function donorAccount(): BelongsTo
    {
        return $this->belongsTo(DonorAccount::class, 'donor_acc_id');
    }

    /** @return HasMany<ConsentedDonorLiveBarangayLoc, $this> */
    public function liveBarangayLocs(): HasMany
    {
        return $this->hasMany(ConsentedDonorLiveBarangayLoc::class, 'consented_donor_acc_id');
    }
}
