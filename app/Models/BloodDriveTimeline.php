<?php

namespace App\Models;

use App\Enums\BloodDriveAction;
use Database\Factories\BloodDriveTimelineFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * R5.3 - a blood drive's own history.
 *
 * The dedicated domain log for a drive, kept separate from `audits` for the
 * same reason the other three timelines are: R5.3 is recruitment and event
 * coordination, not an identity or security event, and R7.1 states the two logs
 * cover entirely disjoint categories.
 *
 * Two structural facts about this table, both of which the rest of the code has
 * to respect:
 *
 * - **There is no `occured_at`.** R5.3 drives never backdate, and R7.5-TAC6
 *   says so explicitly: the unified log aliases `created_at AS occured_at` for
 *   this source and only this source. So `created_at` is not a convenience
 *   default here - it *is* the event time, which is why it is DB-defaulted and
 *   left out of `$fillable`.
 * - **There is no `updated_at`.** Eloquent's default would try to write a
 *   column the table does not have, so timestamps are off and the single
 *   `created_at` is DB-defaulted, exactly as `BloodDriveBsfPartner` does for its
 *   `invited_at`.
 *
 * @property int $id
 * @property int $blood_drive_id
 * @property BloodDriveAction $action
 * @property string $description
 * @property string|null $recorded_by
 * @property int|null $partner_bsf_id
 * @property Carbon $created_at
 */
class BloodDriveTimeline extends Model
{
    /** @use HasFactory<BloodDriveTimelineFactory> */
    use HasFactory;

    protected $table = 'blood_drive_timeline';

    /**
     * The migration has `created_at` but no `updated_at`. See the class
     * docblock: `created_at` is this table's event time, so it is defaulted by
     * the database and never assigned from application code.
     */
    public $timestamps = false;

    protected $fillable = [
        'blood_drive_id',
        'action',
        'recorded_by',
        'description',
        'partner_bsf_id',
    ];

    protected function casts(): array
    {
        return [
            'action' => BloodDriveAction::class,
            'created_at' => 'datetime',
        ];
    }

    public function drive(): BelongsTo
    {
        return $this->belongsTo(BloodDrive::class, 'blood_drive_id');
    }

    /**
     * R5.3-TAC10: the rows a given facility may see, and the one place that rule
     * lives. Deliberately a scope on this model rather than part of the unified
     * R7.5 union, because R7.5-TAC8 names blood drives the exception to its own
     * scoping - a drive follows R5.3's rule here, not the other three sources'
     * custody-based one.
     *
     * The host facility sees every row for the drives it heads. A partner sees
     * only its own accept / decline / withdraw rows, and nothing about the
     * host's management of the drive - not even the `BSF_INVITED` row naming
     * it, which the host recorded.
     *
     * @param  Builder<BloodDriveTimeline>  $query
     * @return Builder<BloodDriveTimeline>
     */
    public function scopeVisibleTo(Builder $query, BsfVerified $viewer): Builder
    {
        $viewerId = $viewer->getKey();

        return $query->where(function (Builder $host) use ($viewerId): void {
            $host->whereHas('drive', fn (Builder $drive): Builder => $drive
                ->where('headed_by_verified_bsf', $viewerId));
        })->orWhere(function (Builder $partner) use ($viewerId): void {
            $partner->where('partner_bsf_id', $viewerId)
                ->whereIn('action', array_column(
                    array_filter(
                        BloodDriveAction::cases(),
                        fn (BloodDriveAction $case): bool => $case->isPartnerResponse(),
                    ),
                    'value',
                ));
        });
    }

    /**
     * R5.3-TAC10, as a filter for the unified domain log: the drives a facility
     * has any relationship to at all. The unified view then narrows the *rows*
     * with `scopeVisibleTo`, so a partner's feed carries only its own responses.
     */
    public function scopeForDriveOf(Builder $query, BsfVerified $viewer): Builder
    {
        return $query->whereHas(
            'drive',
            fn (Builder $drive): Builder => $drive
                ->where('headed_by_verified_bsf', $viewer->getKey())
                ->orWhereHas('partners', fn (Builder $partner): Builder => $partner
                    ->where('partner_bsf_id', $viewer->getKey())),
        );
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'recorded_by');
    }

    /**
     * R5.3-TAC10: the partner named on a partner-response row. Null on every
     * other action, including `BSF_INVITED`.
     */
    public function partnerBsf(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'partner_bsf_id');
    }

    /**
     * R7.5-TAC6: this source's event time. The unified union reads
     * `created_at AS occured_at`; exposing it as a named accessor keeps every
     * reader from reaching for the column directly and risking the conflation
     * the missing `occured_at` exists to prevent.
     */
    public function eventTime(): Carbon
    {
        return $this->created_at;
    }
}
