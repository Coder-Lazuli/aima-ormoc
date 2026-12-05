<?php

namespace App\Models;

use App\Enums\DonorAccountStatus;
use Database\Factories\BloodDriveWillingDonorFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * R5.3-EX14: a donor marking themselves willing to attend a drive.
 *
 * The row is the whole of the donor's part in a drive. It is never visible to
 * anybody else (R5.3-EX17) - staff get an aggregate count, and the only query
 * that resolves these rows to people is the notification audience, which
 * resolves donors the donor has already been notified about.
 *
 * There is no status column, because R5.3 has no pending/withdrawn lifecycle for
 * a vote: the three ways it goes away are a drive being rescheduled (which clears
 * every row, R5.3-EX12), the eligibility sweep (R5.3-EX15), and the donor
 * marking themselves un-willing. "Willing" is the only state a row can be in.
 *
 * R5.3-EX14's two markability conditions - the drive is still upcoming, and the
 * donor is eligible by its date - are a *query* about donors rather than about
 * this row, so they live on `Donor::scopeEligibleByDriveDate()` and are checked
 * by the action that writes here, not by this model.
 *
 * @property int $id
 * @property string $donor_acc_id
 * @property int $blood_drive_id
 * @property Carbon $marked_at
 */
class BloodDriveWillingDonor extends Model
{
    /** @use HasFactory<BloodDriveWillingDonorFactory> */
    use HasFactory;

    protected $table = 'blood_drive_willing_donors';

    /**
     * The migration has no `created_at`/`updated_at`; the row's own age is
     * `marked_at`, which the caller supplies rather than defaulting.
     */
    public $timestamps = false;

    protected $fillable = [
        'donor_acc_id',
        'blood_drive_id',
        'marked_at',
    ];

    protected function casts(): array
    {
        return [
            'marked_at' => 'datetime',
        ];
    }

    public function drive(): BelongsTo
    {
        return $this->belongsTo(BloodDrive::class, 'blood_drive_id');
    }

    public function donorAccount(): BelongsTo
    {
        return $this->belongsTo(DonorAccount::class, 'donor_acc_id');
    }

    /**
     * R5.3-EX16: "active" is the account's own state, so a profile blocked under
     * R2.2 and an account deactivated under R2.1 are excluded here by the same
     * route - neither ever sets `active_status` back on its own.
     */
    public function scopeForActiveAccounts(Builder $query): Builder
    {
        return $query->whereHas(
            'donorAccount',
            fn (Builder $account): Builder => $account->where(
                'active_status',
                DonorAccountStatus::Active->value,
            ),
        );
    }
}
