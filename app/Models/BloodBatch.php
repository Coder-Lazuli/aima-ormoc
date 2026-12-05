<?php

namespace App\Models;

use App\Enums\BloodBatchStage;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Support\ShortCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * R4.2.10, B149: units going to another facility, handed to a courier together. One sender and one target (a facility's
 * stock, or a blood request); the units point at the batch (`blood_units.batch_id`) and the batch holds the target.
 *
 * @property string $id
 * @property int $from_verified_bsf_id
 * @property BloodBatchTarget $target_kind
 * @property int $destination_bsf_id
 * @property string|null $request_id
 * @property BloodBatchStatus $status
 */
class BloodBatch extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'blood_batches';

    protected $fillable = [
        'id',
        'from_verified_bsf_id',
        'target_kind',
        'destination_bsf_id',
        'request_id',
        'status',
        'created_by',
        'created_at',
        'dispatched_at',
        'dispatched_by',
        'closed_at',
        'updated_by',
        'updated_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'target_kind' => BloodBatchTarget::class,
            'status' => BloodBatchStatus::class,
            'created_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'closed_at' => 'datetime',
            'updated_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** The sender, which holds the units while the batch is open or in transit. */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'from_verified_bsf_id');
    }

    /** The receiving facility, verified or not; for a request target, the one that made the request. */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(BloodServiceFacility::class, 'destination_bsf_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(BloodRequest::class, 'request_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'created_by');
    }

    public function dispatchedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'dispatched_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'updated_by');
    }

    /** @return HasMany<BloodUnit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(BloodUnit::class, 'batch_id', 'id');
    }

    /** @return HasMany<BloodBatchTimeline, $this> */
    public function timeline(): HasMany
    {
        return $this->hasMany(BloodBatchTimeline::class, 'blood_batch_id', 'id');
    }

    /** The sender's batches. */
    public function scopeFrom(Builder $query, int|string $bsfVerifiedId): Builder
    {
        return $query->where('from_verified_bsf_id', $bsfVerifiedId);
    }

    /** The batches going to a facility (by its `blood_service_facilities` id). */
    public function scopeTo(Builder $query, int|string $bsfId): Builder
    {
        return $query->where('destination_bsf_id', $bsfId);
    }

    /** Before the courier: the sender may still add, release or move units. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', BloodBatchStatus::Open->value);
    }

    /**
     * The units handed to the courier with this batch, as the record of the handoff has them: the units still in it, those the
     * receiver has taken in and those that came back since are all here, which is what the batch carried. Empty before the handoff.
     *
     * @return Builder<BloodUnit>
     */
    public function handedOffUnits(): Builder
    {
        return BloodUnit::query()->whereIn('serial_number', BloodUnitTimeline::query()
            ->where('batch_id', $this->getKey())
            ->where('action', BloodUnitAction::Transferred->value)
            ->select('blood_id'));
    }

    /**
     * Adds `units_count`: what the batch carries, as the facility asking reads it. For its sender, the units still in it and those
     * handed over with it that have left (received, taken back or back in the system); for its receiver, the units still to come
     * and those it took in. A receipt is the unit's "stored" entry written with the batch under the receiving facility; the same
     * entry under the sender is a return, which the receiver does not count.
     *
     * @param  int  $viewerVerifiedId  the `bsf_verified` id of the facility reading the list
     */
    public function scopeWithUnitsCount(Builder $query, int $viewerVerifiedId): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select($this->getTable().'.*');
        }

        return $query->selectRaw(
            '((select count(*) from blood_units where blood_units.batch_id = blood_batches.id)'
            .' + case when blood_batches.from_verified_bsf_id = ? then'
            .' (select count(distinct handed.blood_id) from blood_unit_timeline handed'
            .' where handed.batch_id = blood_batches.id and handed.action = ?'
            .' and handed.blood_id not in (select blood_units.serial_number from blood_units where blood_units.batch_id = blood_batches.id))'
            .' else (select count(distinct taken.blood_id) from blood_unit_timeline taken'
            .' where taken.batch_id = blood_batches.id and taken.action = ?'
            .' and taken.bsf_verified_id_at_time = (select bsf_verified.id from bsf_verified where bsf_verified.bsf_id = blood_batches.destination_bsf_id))'
            .' end) as units_count',
            [$viewerVerifiedId, BloodUnitAction::Transferred->value, BloodUnitAction::Stored->value],
        );
    }

    /**
     * Adds `waiting_units_count`, the units that are not stored yet, so a list can show each open batch's stage without
     * reading its units one batch at a time.
     */
    public function scopeWithWaitingCount(Builder $query): Builder
    {
        return $query->withCount(['units as waiting_units_count' => fn (Builder $units): Builder => $units
            ->where('status', '!=', BloodUnitStatus::Stored->value)]);
    }

    /** How many of the batch's units are not stored yet (screening or processing). */
    public function waitingUnitCount(): int
    {
        return (int) ($this->waiting_units_count
            ?? $this->units()->where('status', '!=', BloodUnitStatus::Stored->value)->count());
    }

    /**
     * R4.2.10: where an open batch stands before the courier: waiting while any unit is not stored yet, ready when all are.
     * Null once it is no longer open, when the status says it.
     */
    public function stage(): ?BloodBatchStage
    {
        if ($this->status !== BloodBatchStatus::Open) {
            return null;
        }

        return $this->waitingUnitCount() > 0 ? BloodBatchStage::WaitingForScreening : BloodBatchStage::ReadyForPickup;
    }

    /**
     * What the batch reads as: its stage while open, its status after. The sender reads a batch that is ready as just "Ready":
     * "Ready for pickup" would read as something its own facility fetches, when the courier fetches it.
     */
    public function stateLabel(bool $forSender = false): string
    {
        $stage = $this->stage();

        if ($forSender && $stage === BloodBatchStage::ReadyForPickup) {
            return 'Ready';
        }

        return ($stage ?? $this->status)->getLabel();
    }

    /**
     * How far an open batch is from the courier, in words, for the line under its status ("2 of 3 still in screening"); null
     * once it is no longer open.
     */
    public function progressLine(): ?string
    {
        if ($this->status !== BloodBatchStatus::Open) {
            return null;
        }

        $total = $this->units()->count();

        if ($total === 0) {
            return 'No unit in it yet.';
        }

        $waiting = $this->waitingUnitCount();

        if ($waiting > 0) {
            return sprintf('%d of %d still in screening.', $waiting, $total);
        }

        return $total === 1 ? 'The unit is stored.' : sprintf('All %d units are stored.', $total);
    }

    /** A short reference for the batch, as a request has. */
    public function reference(): string
    {
        return ShortCode::of((string) $this->getKey());
    }
}
