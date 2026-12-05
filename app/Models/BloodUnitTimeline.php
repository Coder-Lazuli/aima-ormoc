<?php

namespace App\Models;

use App\Enums\BloodUnitAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BloodUnitTimeline extends Model
{
    protected $table = 'blood_unit_timeline';

    public $timestamps = false;

    protected $fillable = [
        'blood_id',
        'action',
        // R4.2.5: a crossmatch result is a fact about a (unit, patient) pairing:
        // patient_id is the patient tested, and request_id the open request of
        // theirs it was recorded against.
        // R4.2.7: populated on a slot-link RESERVED / RESERVATION_CLEARED so the
        // history survives later changes to the unit's own fields.
        'request_id',
        'request_unit_id',
        'patient_id',
        // R4.2.10: the batch the entry is about, so a unit's history says which batch it was added to, moved from, handed
        // over in, received from or returned with.
        'batch_id',
        'recorded_by',
        'bsf_verified_id_at_time',
        'description',
        'notes',
        'voided_at',
        'voided_by',
        'occured_at',
    ];

    protected function casts(): array
    {
        return [
            'action' => BloodUnitAction::class,
            'voided_at' => 'datetime',
            'occured_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function bloodUnit(): BelongsTo
    {
        return $this->belongsTo(BloodUnit::class, 'blood_id', 'serial_number');
    }

    /**
     * R4.2.5: the request whose patient this row pertains to, where the action
     * is a crossmatch result or a slot-link reservation. Absent on every other
     * action, so this is never a general "what was this unit reserved for"
     * pointer - the unit's own request_id/request_unit_id remain the authority
     * for its current standing.
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(BloodRequest::class, 'request_id');
    }

    /** R4.2.5: the patient a crossmatch result is about; null on any other row, and once the patient has been deleted. */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    /** R4.2.5: the slot linked to the unit at the moment this row was recorded. */
    public function requestUnit(): BelongsTo
    {
        return $this->belongsTo(BloodRequestUnit::class, 'request_unit_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'recorded_by');
    }

    public function bsfVerifiedAtTime(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'bsf_verified_id_at_time');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'voided_by');
    }

    /**
     * R4.2.8 — a backdated correction retires the erroneous row by voiding it,
     * never by deleting it, so the history keeps the fact that the mistake was
     * made and later corrected. Distinct from `donation_attempt_timeline`'s
     * deferral-specific void, which is a narrower mechanism on a different
     * table (App. A).
     */
    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /**
     * The surviving events, in the order R4.2.8 recomputes from: by real-world
     * occurrence, with `id` only as the tie-breaker. `occured_at` leads because
     * staff routinely backdate an entry to when something actually happened, so
     * insert order is not event order.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNotVoided(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    /**
     * R7.4 - a facility sees a unit's rows only for the periods it actually held
     * custody of that unit. `bsf_verified_id_at_time` is stamped from
     * `blood_units.kept_by_verified_bsf` at insert and never modified
     * afterwards, so the column is a historical fact rather than a live pointer
     * and no join is needed. A unit that leaves and comes back therefore shows
     * only the new window, with no reconstruction of the old one.
     *
     * A null facility yields an empty whereIn, which compiles to `0 = 1` - an
     * empty result rather than an unfiltered one. Same idiom, and same reason,
     * as DomainLogQuery::scopedTo, so the two readers of this column cannot
     * drift in how they fail.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleToFacility(Builder $query, int|string|null $bsfVerifiedId): Builder
    {
        return $query->whereIn(
            'bsf_verified_id_at_time',
            $bsfVerifiedId === null ? [] : [$bsfVerifiedId],
        );
    }
}
