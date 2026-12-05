<?php

namespace App\Models;

use App\Enums\DonorAccountStatus;
use App\Support\PublicFileUrl;
use Database\Factories\BloodDriveFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * R5.3 - a scheduled collection event hosted by a verified BSF.
 *
 * There is deliberately no status column. `requirements.md` R5.3 derives the
 * drive's state from `start`, `end` and `cancelled_at` alone, and states that
 * nothing about it is staff-set. A stored status would let a stale row
 * disagree with the clock, and the migration never had one.
 *
 * Cancellation is an overlay, not a fourth state. `decisions.md` R5.3 scopes
 * re-validation to "not yet finished (upcoming or ongoing, *regardless of
 * cancellation*)", which is only expressible if the time phase and the
 * cancellation are independent dimensions - a cancelled drive is still
 * upcoming/ongoing/finished, and only `isCancelled()` distinguishes it. That is
 * why `isFinished()` deliberately ignores `cancelled_at`: R5.3's own rules
 * ("cancellation is not possible once the drive has finished", "a
 * cancellation may be reverted only while the drive has not finished") have to
 * remain answerable for a drive that was cancelled before it finished.
 *
 * Nothing here reads the clock at construction time - every accessor is a
 * method, so a caller states which "now" it means.
 *
 * @property int $id
 * @property string $venue_coordinates
 * @property string|null $banner_path
 * @property Carbon $start
 * @property Carbon $end
 * @property array|null $organization_partners
 * @property int $headed_by_verified_bsf
 * @property string $created_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_by
 */
class BloodDrive extends Model
{
    /** @use HasFactory<BloodDriveFactory> */
    use HasFactory;

    protected $table = 'blood_drives';

    protected $fillable = [
        // R3.6: a drive's venue is set with the same map picker as a facility's,
        // so it carries a pin and a geocoded address rather than a free-text
        // description.
        'venue_name',
        'venue_latitude',
        'venue_longitude',
        'complete_address',
        'start',
        'end',
        'organization_partners',
        'banner_path',
        'headed_by_verified_bsf',
        'created_by',
        'cancelled_at',
        'cancelled_by',
    ];

    protected function casts(): array
    {
        return [
            'venue_latitude' => 'float',
            'venue_longitude' => 'float',
            'start' => 'datetime',
            'end' => 'datetime',
            'cancelled_at' => 'datetime',
            'organization_partners' => 'array',
        ];
    }

    /** Public URL of the optional cover image used everywhere donors see this drive. */
    protected function bannerUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => blank($this->banner_path)
            ? null
            : PublicFileUrl::forRequest(Storage::disk('public')->url($this->banner_path)));
    }

    /**
     * The cover photo's width and height, for a link preview that must name the picture's real size; null when the drive
     * has none or the file cannot be read.
     *
     * @return array{int, int}|null
     */
    public function bannerSize(): ?array
    {
        if (blank($this->banner_path)) {
            return null;
        }

        $size = rescue(fn () => getimagesize(Storage::disk('public')->path($this->banner_path)), false, report: false);

        return is_array($size) && $size[0] > 0 && $size[1] > 0 ? [(int) $size[0], (int) $size[1]] : null;
    }

    /** The facility that organised the drive. R5.3: either kind may host. */
    public function headedBy(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'headed_by_verified_bsf');
    }

    /**
     * R5.3-TAC7: the administrator who created the drive. Both this and
     * `cancelledBy` are UUID foreign keys to `bsf_staff_accounts` whose column
     * comments say "must be ADMIN", so neither can resolve to a plain staff
     * account through any code path.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'created_by');
    }

    /**
     * R5.3-TAC7's other half: the administrator who cancelled it, and null
     * whenever the drive is not cancelled. Cleared together with `cancelled_at`
     * on reversal, so this and the flag are always both set or both null.
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'cancelled_by');
    }

    /**
     * Partner facilities. Declined and withdrawn invitations are deleted rather
     * than flagged, so a row here means "invited or accepted" - filter on
     * `accepted_at` for the latter.
     */
    public function partners(): HasMany
    {
        return $this->hasMany(BloodDriveBsfPartner::class, 'blood_drive_id');
    }

    /**
     * R5.3-TAC5: the drive's own history. Every mutating action lands here in the
     * same transaction as the change it records, which is why this is a plain
     * relation rather than something derived - the log is the record, and there
     * is no stored status that could disagree with it.
     */
    public function timeline(): HasMany
    {
        return $this->hasMany(BloodDriveTimeline::class, 'blood_drive_id');
    }

    /**
     * R5.3-EX17: the donors who marked themselves willing, as rows. Visible only
     * to the donor who cast each one; staff get {@see willingDonorCount()} and
     * never this relation.
     */
    public function willingDonors(): HasMany
    {
        return $this->hasMany(BloodDriveWillingDonor::class, 'blood_drive_id');
    }

    /**
     * R5.3-TAC15: the aggregate headcount, counting only donors whose account is
     * currently ACTIVE.
     *
     * An aggregate and never identities, because R5.3-EX17 gives staff a count
     * only. A deactivated, suspended or blocked donor's row is *excluded* rather
     * than deleted (EX16), so it starts counting again on its own the moment the
     * account returns to ACTIVE, with no re-vote.
     */
    public function willingDonorCount(): int
    {
        return $this->willingDonors()
            ->whereHas('donorAccount', fn (Builder $query): Builder => $query
                ->where('active_status', DonorAccountStatus::Active->value))
            ->count();
    }

    /**
     * R5.3-EX16's exclusion as a relation, for the notification audience that
     * "counts a deactivated donor's row never" shares.
     *
     * @return HasMany<BloodDriveWillingDonor>
     */
    public function willingDonorsWithActiveAccounts(): HasMany
    {
        return $this->willingDonors()->whereHas(
            'donorAccount',
            fn (Builder $query): Builder => $query->where(
                'active_status',
                DonorAccountStatus::Active->value,
            ),
        );
    }

    /**
     * R5.3's "linked" definition: any donation attempt or blood unit naming
     * this drive. One definition, used by the schedule/venue freeze (EX12), the
     * link guard's participation test (TAC4) and any "is anything pointing at
     * this" question, so they cannot drift apart.
     */
    public function donationAttempts(): HasMany
    {
        // Every facility's attempts: a partner's attempt freezes the host's schedule too. Inside a panel
        // a plain DonationAttempt query is narrowed to the facility the staff member works in, which
        // would hide it; this relation answers "is anything pointing at this drive", not "whose".
        return $this->hasMany(DonationAttempt::class, 'from_blood_drive_id')->withoutGlobalScopes();
    }

    /** `true` once `end` has passed, regardless of cancellation. */
    public function isFinished(): bool
    {
        return $this->end->isPast();
    }

    /** The phrase `decisions.md` R5.3 uses; EX9, EX11 and EX15 all key off it. */
    public function isNotYetFinished(): bool
    {
        return ! $this->isFinished();
    }

    public function isUpcoming(): bool
    {
        return $this->start->isFuture();
    }

    /**
     * `true` from `start` on, finished or not. R5.3: once started, nothing about a drive can
     * be changed (schedule, venue, organization partners, partnerships); only cancelling is left.
     */
    public function hasStarted(): bool
    {
        return ! $this->isUpcoming();
    }

    public function isOngoing(): bool
    {
        return ! $this->start->isFuture() && ! $this->isFinished();
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** R5.3-EX6/TAC4: the acting facility hosted the drive, or accepted a partnership. */
    public function hasAcceptedPartner(BsfVerified|int $partner): bool
    {
        $partnerId = $partner instanceof BsfVerified ? $partner->getKey() : $partner;

        return $this->partners()
            ->where('partner_bsf_id', $partnerId)
            ->whereNotNull('accepted_at')
            ->exists();
    }

    /** R5.3-EX8/TAC4: cancellation is never a participation test. */
    public function isHostedBy(BsfVerified|int $bsf): bool
    {
        $bsfId = $bsf instanceof BsfVerified ? $bsf->getKey() : $bsf;

        return (int) $this->headed_by_verified_bsf === (int) $bsfId;
    }

    public function hasLinks(): bool
    {
        return $this->donationAttempts()->exists();
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->where('start', '>', now());
    }

    public function scopeOngoing(Builder $query): Builder
    {
        return $query->where('start', '<=', now())->where('end', '>', now());
    }

    public function scopeFinished(Builder $query): Builder
    {
        return $query->where('end', '<=', now());
    }

    /**
     * R5.3-EX15's re-validation scope, and the one "not finished" the schedule
     * and cancellation rules need. Includes cancelled drives, which are still
     * revertible until they finish.
     */
    public function scopeNotYetFinished(Builder $query): Builder
    {
        return $query->where('end', '>', now());
    }

    public function scopeCancelled(Builder $query): Builder
    {
        return $query->whereNotNull('cancelled_at');
    }

    /**
     * The donor schedule never lists a cancelled drive: there is nothing to
     * attend, so there is nothing to browse. Staff keep seeing cancelled
     * drives through the resource, and execution-time vote guards still refuse
     * a vote for one cancelled after rendering.
     */
    public function scopeNotCancelled(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    /**
     * R5.3 (drafted): the drives a facility may link a donation attempt to - the one
     * definition the picker lists and the link guard enforces, so the two cannot drift.
     *
     * Participation (the host, or an accepted partner), a drive that has started, and one
     * not cancelled. The drive's end is deliberately not asked: a venue without a PC
     * records its attempts days later, so a finished drive stays linkable.
     */
    public function scopeLinkableBy(Builder $query, BsfVerified|int $bsf): Builder
    {
        $bsfId = $bsf instanceof BsfVerified ? $bsf->getKey() : $bsf;

        return $query
            ->whereNull('blood_drives.cancelled_at')
            ->where('blood_drives.start', '<=', now())
            ->where(function (Builder $query) use ($bsfId): void {
                $query->where('blood_drives.headed_by_verified_bsf', $bsfId)
                    ->orWhereHas('partners', fn (Builder $partner): Builder => $partner
                        ->where('partner_bsf_id', $bsfId)
                        ->whereNotNull('accepted_at'));
            });
    }

    /** Whether a moment falls inside the drive's own hours, both ends inclusive. */
    public function containsTime(Carbon $moment): bool
    {
        return $moment->gte($this->start) && $moment->lte($this->end);
    }
}
