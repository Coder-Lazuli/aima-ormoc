<?php

namespace App\Models;

use App\Enums\BloodUnitStatus;
use App\Enums\DerivationType;
use App\Enums\ScreeningMarker;
use App\Enums\ScreeningResult;
use App\Services\BloodUnits\BloodUnitExpiry;
use Carbon\CarbonInterface;
use Database\Factories\BloodUnitFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

class BloodUnit extends Model
{
    /** @use HasFactory<BloodUnitFactory> */
    use HasFactory;

    /**
     * blood_units has no created_at column; it tracks added_at/updated_at
     * instead. Nulling CREATED_AT stops Eloquent from inserting a column that
     * does not exist while keeping the default auto-managed updated_at.
     */
    public const CREATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'blood_units';

    protected $primaryKey = 'serial_number';

    protected $fillable = [
        'serial_number',
        // R4.2.9: the DIN and product code printed on the unit's own ISBT 128
        // label, when it arrived with one. Independent of serial_number.
        'external_serial_number',
        'external_din',
        'external_product_code',
        'type',
        'rh_factor',
        'component',
        'anticoagulant',
        'additive_solution',
        'root_id',
        'parent_id',
        'derivation_type',
        'max_approx_volume_ml',
        'current_approx_volume_ml',
        'min_temp_c',
        'max_temp_c',
        'donor_id',
        'status',
        'kept_by_verified_bsf',
        'source_bsf_id',
        // R4.2.10: the batch the unit is in; the batch holds the target.
        'batch_id',
        'request_id',
        'request_unit_id',
        'collection',
        'expiration',
        'malaria',
        'syphilis_tpha',
        'hbsag',
        'hiv_ag_ab',
        'anti_hcv',
        'final_screened_by',
        'final_screened_at',
        'added_by',
        'added_at',
        'updated_by',
        'updated_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'serial_number' => 'string',
            'derivation_type' => DerivationType::class,
            'status' => BloodUnitStatus::class,
            'max_approx_volume_ml' => 'integer',
            'current_approx_volume_ml' => 'integer',
            'min_temp_c' => 'integer',
            'max_temp_c' => 'integer',
            'request_unit_id' => 'integer',
            'version' => 'integer',
            'collection' => 'datetime',
            'expiration' => 'datetime',
            'malaria' => 'boolean',
            'syphilis_tpha' => 'boolean',
            'hbsag' => 'boolean',
            'hiv_ag_ab' => 'boolean',
            'anti_hcv' => 'boolean',
            'final_screened_at' => 'datetime',
            'added_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }

    /** What facilities held of this unit when they handed it over (R7.4). Read only through a facility's own rows. */
    public function custodySnapshots(): HasMany
    {
        return $this->hasMany(BloodUnitCustodySnapshot::class, 'blood_id', 'serial_number');
    }

    public function keptBy(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'kept_by_verified_bsf');
    }

    public function sourceBsf(): BelongsTo
    {
        return $this->belongsTo(BloodServiceFacility::class, 'source_bsf_id');
    }

    /**
     * R4.2.10: the facility the unit is set aside for: its batch's destination (a `blood_service_facilities` row, verified or
     * not). A unit set aside for a facility is always in a batch, so there is no column of its own.
     */
    public function destinationBsf(): HasOneThrough
    {
        return $this->hasOneThrough(BloodServiceFacility::class, BloodBatch::class, 'id', 'id', 'batch_id', 'destination_bsf_id');
    }

    /** @var array<string, int> destinations by batch id; a batch's destination never changes, so this is safe to keep */
    private static array $batchDestinations = [];

    /**
     * R4.2.10: `destination_bsf_id` is read-only and derived: the destination of the unit's batch, or null when it is in none.
     * (It was a column before batches; the batch is the one place that says where a unit goes.)
     */
    protected function destinationBsfId(): Attribute
    {
        return Attribute::get(function (): ?int {
            $batchId = $this->batch_id;

            if ($batchId === null) {
                return null;
            }

            if (! isset(self::$batchDestinations[$batchId])) {
                $destination = BloodBatch::query()->whereKey($batchId)->value('destination_bsf_id');

                if ($destination === null) {
                    return null;
                }

                self::$batchDestinations[$batchId] = (int) $destination;
            }

            return self::$batchDestinations[$batchId];
        });
    }

    public function requestUnit(): BelongsTo
    {
        return $this->belongsTo(BloodRequestUnit::class, 'request_unit_id');
    }

    /** R4.2.10: the batch the unit is in, if any. */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(BloodBatch::class, 'batch_id');
    }

    /**
     * R4.2.1/R4.2.2: the request this unit is destined for. Carried from the
     * attempt at collection; on the PROCESSING path it is only set on a child
     * at the moment that child is matched to an open slot. An unmatched
     * leftover keeps both this and request_unit_id NULL.
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(BloodRequest::class, 'request_id');
    }

    /** R4.2.4, B76: passed or failed, or null until the donation is screened. The markers themselves are not shown without a reveal. */
    public function screeningResult(): ?ScreeningResult
    {
        return ScreeningResult::of($this->final_screened_at, $this->only(array_column(ScreeningMarker::cases(), 'value')));
    }

    /**
     * R4.2.2: "reserved" is a computed display distinction, never a stored
     * blood_status value. A unit stays STORED whether reserved or not.
     */
    public function isReserved(): bool
    {
        return $this->request_unit_id !== null || $this->batch_id !== null;
    }

    /**
     * R4.1 UI note: the standing a produced unit is shown with. "Stored,
     * unreserved" is only true once the unit has actually reached STORED - a
     * unit still being processed or held in quarantine has no standing yet, and
     * labelling it "stored" would be false.
     */
    /**
     * R4.2.8: what a list or page should say about this unit's expiry, computed
     * from the column and never stored. Null when there is nothing to say.
     */
    public function expiryNotice(): ?string
    {
        $due = $this->dueAt();

        if ($due === null || in_array($this->status->value, BloodUnitExpiry::exemptStatuses(), true)) {
            return $this->status === BloodUnitStatus::ToDiscard && $due?->isPast() ? 'Expired' : null;
        }

        if ($due->isPast()) {
            return 'Expired';
        }

        // A component waiting for its result is lost with its donation's whole-blood unit when that expires first, so
        // the note names that unit rather than leaving the component's own, later date to contradict it.
        $subject = $this->expiration !== null && $due->lt($this->expiration) ? 'Donation unit expires' : 'Expires';

        return match (true) {
            $due->lt(now()->addHour()) => $subject.' in '.BloodUnitExpiry::timeLeft($due),
            $due->isToday() => $subject.' today at '.$due->format('g:i A'),
            $due->isTomorrow() => $subject.' tomorrow at '.$due->format('g:i A'),
            default => null,
        };
    }

    /** B98: expires within the next 48 hours, not yet past, in a status the clock reaches. */
    public function expiresSoon(): bool
    {
        $due = $this->dueAt();

        return $due !== null
            && $due->isFuture()
            && $due->lte(now()->addHours(BloodUnitExpiry::SOON_HOURS))
            && ! in_array($this->status->value, BloodUnitExpiry::exemptStatuses(), true);
    }

    /** B98: red once expired, amber for the 48 hours before. */
    public function expiryColor(): ?string
    {
        return match (true) {
            $this->expiryNotice() === 'Expired' => 'danger',
            $this->expiresSoon() => 'warning',
            default => null,
        };
    }

    /**
     * B98: the units that expire within the next 48 hours, in a status the clock reaches: by their own expiration, and
     * for a unit still quarantined, by its donation's whole-blood unit's as well (dueAt()). A unit already past due is
     * not among them, which is how the lists tell it apart.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeExpiringSoon(Builder $query): Builder
    {
        $table = $this->getTable();
        $window = [now(), now()->addHours(BloodUnitExpiry::SOON_HOURS)];

        return $query
            ->whereNotIn('status', BloodUnitExpiry::exemptStatuses())
            ->where(fn (Builder $due): Builder => $due
                ->whereBetween('expiration', $window)
                ->orWhere(fn (Builder $deadline): Builder => $deadline
                    ->where('status', BloodUnitStatus::Quarantined->value)
                    ->whereExists(fn ($root) => $root->selectRaw('1')
                        ->from($table.' as root')
                        ->whereColumn('root.serial_number', $table.'.root_id')
                        ->whereBetween('root.expiration', $window))));
    }

    /**
     * R4.2.4, R4.2.8, B79: the moment this unit is held for discard if nothing has settled it. Its own expiration, except
     * that a unit still waiting for its donation's screening result is due no later than the whole-blood unit it came
     * from: the result must be recorded before that unit's own expiration, so a component that lasts longer
     * (packed RBC with additive, fresh frozen plasma) is held for discard for an absent result at that moment.
     */
    public function dueAt(): ?CarbonInterface
    {
        if ($this->status !== BloodUnitStatus::Quarantined || $this->root_id === null || $this->root_id === $this->serial_number) {
            return $this->expiration;
        }

        $rootExpiration = $this->root?->expiration;

        return match (true) {
            $rootExpiration === null => $this->expiration,
            $this->expiration === null => $rootExpiration,
            default => $rootExpiration->lessThan($this->expiration) ? $rootExpiration : $this->expiration,
        };
    }

    /**
     * R4.2.3, R4.2.8: why this unit cannot be $doing ("splitting", "discarding") while it is reserved, or null when
     * nothing stops it. A unit linked to a request slot is released from the request first (unless $linkedBlocks is
     * false: a linked unit can be discarded, which releases the slot); one set aside for a facility has its
     * reservation cleared first.
     */
    public function reservationBlockReason(string $doing, bool $linkedBlocks = true): ?string
    {
        // A unit linked to a request slot is released from the request, which also takes it out of the batch it is in.
        if ($this->request_unit_id !== null) {
            return $linkedBlocks
                ? "This unit is linked to a blood request. Release it from the request (Manage, Release from request) before {$doing} it."
                : null;
        }

        // R4.2.10: any other unit in a batch is changed from its batch, which also ends its reservation.
        if ($this->batch_id !== null) {
            return sprintf('This unit is in batch %s. Release it from the batch before %s it.', $this->batch?->reference() ?? '', $doing);
        }

        return null;
    }

    /**
     * R4.2.2: a stored unit that is spoken for (linked to a request slot or set aside for a facility) is listed as
     * Reserved, not as Stored. A display only: its status stays STORED. A unit past its expiration is not listed as
     * reserved, since it is held for discard.
     */
    public function isListedReserved(): bool
    {
        return $this->displayStatus() === BloodUnitStatus::Stored && $this->isReserved();
    }

    public function standingLabel(): string
    {
        // A unit past its expiration is held for discard whatever it was, even before the timer or a view settles it.
        if ($this->displayStatus() === BloodUnitStatus::ToDiscard) {
            return 'Not yet stored';
        }

        if ($this->isReserved()) {
            return 'Reserved';
        }

        return $this->status === BloodUnitStatus::Stored
            ? 'Stored, unreserved'
            : 'Not yet stored';
    }

    /**
     * R4.2.8: the status a list shows. A unit past its expiration is moved to TO_DISCARD by the timer or when it is
     * opened, so for the minutes before that it is still stored under its old status; a list never writes, so it
     * shows such a unit as it is about to be: awaiting discard.
     */
    public function displayStatus(): BloodUnitStatus
    {
        $due = $this->dueAt();

        return $due !== null
            && $due->isPast()
            && ! in_array($this->status->value, BloodUnitExpiry::exemptStatuses(), true)
            ? BloodUnitStatus::ToDiscard
            : $this->status;
    }

    /**
     * Units past their expiration that the timer has not yet moved to TO_DISCARD (see displayStatus()), and, for a unit
     * still quarantined, those whose donation's whole-blood unit has expired without the result being recorded
     * (dueAt()).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePastDue(Builder $query): Builder
    {
        $table = $this->getTable();

        return $query
            ->whereNotIn('status', BloodUnitExpiry::exemptStatuses())
            ->where(fn (Builder $due): Builder => $due
                ->where('expiration', '<', now())
                ->orWhere(fn (Builder $deadline): Builder => $deadline
                    ->where('status', BloodUnitStatus::Quarantined->value)
                    ->whereExists(fn ($root) => $root->selectRaw('1')
                        ->from($table.' as root')
                        ->whereColumn('root.serial_number', $table.'.root_id')
                        ->where('root.expiration', '<', now()))));
    }

    /** Unexpired reserved units still on the shelf, including reservations for other facilities. */
    public function scopeStoredReserved(Builder $query): Builder
    {
        return $query->where('blood_units.status', BloodUnitStatus::Stored->value)
            ->notPastDue()
            ->where(fn (Builder $reserved): Builder => $reserved
                ->whereNotNull('blood_units.batch_id')
                ->orWhereNotNull('blood_units.request_unit_id'));
    }

    /**
     * The rest: not past their expiration, or already settled by status.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeNotPastDue(Builder $query): Builder
    {
        return $query->whereNot(fn (Builder $due): Builder => $due->pastDue());
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_id');
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'added_by');
    }

    public function timeline(): HasMany
    {
        return $this->hasMany(BloodUnitTimeline::class, 'blood_id', 'serial_number');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'updated_by');
    }

    /**
     * R4.2.7: units coming to this facility, which has not taken them in: ones the courier has (in transit) and
     * ones set aside for it that are still at the sender (offered). They are still the sender's to account for, so
     * R7.4's custodian scope does not apply: these are the units the receiving side may see in order to refuse them
     * or confirm receipt. `$bsfId` is the facility's `blood_service_facilities` id, not its verified-facility id. A
     * unit sent outside the verified network is not here, for anyone: it comes back through Add external units (R4.2.9).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInboundTo(Builder $query, int $bsfId): Builder
    {
        return $query
            ->setAsideFor($bsfId)
            ->where(fn (Builder $stage): Builder => $stage
                ->where('status', BloodUnitStatus::InTransit->value)
                ->orWhere(fn (Builder $offered): Builder => $offered->offeredTo($bsfId)));
    }

    /**
     * R4.2.7: units set aside for this facility that the sender still holds in stock, before any courier: the
     * ones the facility may still refuse. Not past their expiration, since a unit past it is held for discard.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOfferedTo(Builder $query, int $bsfId): Builder
    {
        return $query
            ->where('status', BloodUnitStatus::Stored->value)
            ->setAsideFor($bsfId)
            ->notPastDue()
            ->whereDoesntHave('keptBy', fn (Builder $holder): Builder => $holder->where('bsf_id', $bsfId));
    }

    /**
     * R4.2.10: units in a batch for this facility (its `blood_service_facilities` id), whatever the batch's stage.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSetAsideFor(Builder $query, int $bsfId): Builder
    {
        return $query->whereExists(fn ($batch) => $batch->selectRaw('1')
            ->from('blood_batches')
            ->whereColumn('blood_batches.id', $this->getTable().'.batch_id')
            ->where('blood_batches.destination_bsf_id', $bsfId));
    }

    /** Whether this unit is set aside for the facility (its `blood_service_facilities` id) and not yet with a courier. */
    public function isOfferedTo(int $bsfId): bool
    {
        return $this->status === BloodUnitStatus::Stored
            && (int) $this->destination_bsf_id === $bsfId
            && (int) $this->keptBy?->bsf_id !== $bsfId
            && $this->displayStatus() === BloodUnitStatus::Stored;
    }

    /**
     * A stored unit that is spoken for by someone else: it is in a batch, or it is linked to a
     * request slot that is not one of this facility's own requests (another facility's, or an
     * unverified facility's). Such a unit is leaving, so it is Outbound; a unit reserved for the
     * facility's own request stays in stock.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeReservedForOthers(Builder $query, int $verifiedBsfId): Builder
    {
        return $query
            ->where('status', BloodUnitStatus::Stored->value)
            ->where(fn (Builder $inner): Builder => $inner
                ->whereNotNull('batch_id')
                ->orWhereHas('requestUnit.request', fn (Builder $request): Builder => $request
                    ->where(fn (Builder $other): Builder => $other
                        ->whereNull('from_verified_bsf_id')
                        ->orWhere('from_verified_bsf_id', '!=', $verifiedBsfId)
                        ->orWhereNotNull('from_unverified_bsf_id'))));
    }

    /**
     * R7.4-AC2/TAC3 — a unit's field-level data is visible only to its current
     * custodian. `kept_by_verified_bsf` is the live custody pointer, so this
     * scope enforces the rule at the model level rather than relying on
     * Filament's tenancy global scope being correctly registered.
     *
     * A null facility yields an empty whereIn, which compiles to `0 = 1` —
     * an empty result rather than an unfiltered one. Same idiom as
     * BloodUnitTimeline::scopeVisibleToFacility and Audit::scopeVisibleTo.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, int|string|null $bsfVerifiedId): Builder
    {
        return $query->whereIn(
            'kept_by_verified_bsf',
            $bsfVerifiedId === null ? [] : [$bsfVerifiedId],
        );
    }
}
