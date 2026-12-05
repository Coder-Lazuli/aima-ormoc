<?php

namespace App\Models;

use App\Enums\DonorAccountStatus;
use App\Enums\DonorNotificationGroup;
use Database\Factories\DonorAccountFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

class DonorAccount extends Model
{
    /** @use HasFactory<DonorAccountFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'user_id',
        'active_status',
        'created_by',
        'created_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'string',
            'active_status' => DonorAccountStatus::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * R2.1: an ACTIVE donor account. The only accounts allowed to sign in.
     *
     * A single definition of "allowed to act", shared by the `donor` auth
     * provider (sign-in) and every authorization check, so a DEACTIVATED or
     * SUSPENDED donor is refused at exactly the same threshold in both places —
     * mirroring BsfStaffAccount::scopeActive().
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active_status', DonorAccountStatus::Active);
    }

    /**
     * The in-memory twin of scopeActive(), for single-row checks.
     */
    public function isActive(): bool
    {
        return $this->active_status === DonorAccountStatus::Active;
    }

    public function isDeactivated(): bool
    {
        return $this->active_status === DonorAccountStatus::Deactivated;
    }

    /**
     * R2.1: who may hold a session. A deactivated donor signs in, to confirm reactivating (the web panel admits them
     * the same way, User::canAccessPanel); a suspended one never does.
     */
    public function canSignIn(): bool
    {
        return $this->isActive() || $this->isDeactivated();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function liveTrackingConsent(): HasOne
    {
        return $this->hasOne(ConsentedLivetrackingDonorAcc::class, 'donor_acc_id');
    }

    /**
     * R6.2/R6.3: the account's own opt-out from OPERATIONAL notifications.
     */
    public function operationalNotifBreak(): HasOne
    {
        return $this->hasOne(DonorOperationalNotifBreak::class, 'donor_acc_id');
    }

    /**
     * R6.4: the groups of operational notices the donor has switched off.
     *
     * @return HasMany<DonorNotificationPreference>
     */
    public function notificationOptOuts(): HasMany
    {
        return $this->hasMany(DonorNotificationPreference::class, 'donor_acc_id');
    }

    /** R6.4: whether the donor has switched this group of operational notices off. */
    public function mutes(DonorNotificationGroup $group): bool
    {
        return $this->notificationOptOuts()->where('group', $group->value)->exists();
    }

    /**
     * R5.3-EX14: the drives this account has marked itself willing for.
     *
     * Keyed on the *account*, not the donor row, because the vote is anchored on
     * `donor_acc_id` — R2.1 lets an account exist without one being reachable
     * any other way, and the account is what the exclusion in EX16 is written
     * against.
     *
     * Scoped from the account rather than from the donor so R5.3-EX17's rule
     * ("visible only to the donor who created it") is a property of the query:
     * there is no path from here to another account's rows.
     *
     * @return HasMany<BloodDriveWillingDonor>
     */
    public function willingDonors(): HasMany
    {
        return $this->hasMany(BloodDriveWillingDonor::class, 'donor_acc_id');
    }

    /**
     * The donor record is linked through the user's profile
     * (donors.profile_id == users.profile_id).
     */
    public function donor(): HasOneThrough
    {
        return $this->hasOneThrough(
            Donor::class,
            User::class,
            'id',
            'profile_id',
            'user_id',
            'profile_id',
        );
    }
}
