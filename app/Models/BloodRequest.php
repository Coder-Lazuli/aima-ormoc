<?php

namespace App\Models;

use App\Enums\BloodRequestStatus;
use App\Enums\BsfStatus;
use App\Enums\DonationAttemptStatus;
use App\Enums\RequestUnitStatus;
use App\Support\ShortCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BloodRequest extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'blood_requests';

    protected $fillable = [
        'id',
        'is_emergency',
        'status',
        'patient_name',
        'patient_id',
        'physician',
        'physician_personnel_id',
        'blood_type',
        'rh_factor',
        'published_at',
        'published_by',
        'from_unverified_bsf_id',
        'from_verified_bsf_id',
        'requested_by',
        'requested_at',
        'updated_by',
        'updated_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'is_emergency' => 'boolean',
            'status' => BloodRequestStatus::class,
            'published_at' => 'datetime',
            'requested_at' => 'datetime',
            'updated_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** The facility's patient this request is for; null for a paper request, and once the name has been cleared. */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function units(): HasMany
    {
        return $this->hasMany(BloodRequestUnit::class, 'blood_request_id');
    }

    /** R4.2.10: the batches made for this request, by whoever sent them (a page shows only the ones its facility is party to). */
    public function batches(): HasMany
    {
        return $this->hasMany(BloodBatch::class, 'request_id');
    }

    /** B68: the request's history, its own events and its slots'. */
    public function timeline(): HasMany
    {
        return $this->hasMany(RequestUnitTimeline::class, 'blood_request_id');
    }

    /**
     * R5.1: publication is the one-way door that opens a request to the network
     * and, once R7.4's public tier lands, to anonymous visitors. `published_at`
     * is set once and never nulled, so a request that should stop being
     * actionable is cancelled rather than un-published.
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->whereNotNull('published_at');
    }

    /**
     * R7.4: the donation attempts currently being addressed by an in-progress
     * donation.
     *
     * A relation so the public card's "donations ongoing" figure reads the
     * terminal list from DonationAttemptStatus::isOpen() rather than repeating
     * it, keeping R7.4-TAC's `status NOT IN (terminal states)` and the enum's
     * own definition of an open attempt from drifting apart. Needs a `requests`
     * inverse to exist on DonationAttempt; declared here and there together.
     */
    public function ongoingAttempts(): HasMany
    {
        // Every facility's attempts toward a request count, so a panel's tenancy scope (this facility's own
        // attempts only) must not narrow it.
        return $this->hasMany(DonationAttempt::class, 'request_id')
            ->withoutGlobalScopes()
            ->whereIn('status', array_values(array_map(
                fn (DonationAttemptStatus $status): string => $status->value,
                array_filter(DonationAttemptStatus::cases(), fn (DonationAttemptStatus $status): bool => $status->isOpen()),
            )));
    }

    /**
     * R7.4's aggregate card, as three correlated counts on the request query.
     *
     * Aggregated across every component on purpose: R7.4 forbids the public tier
     * any per-component breakdown, so the counts are per-request totals and the
     * component column is never selected. Expressed as withCount rather than
     * loaded rows so a request's slots are counted in the database and never
     * materialized - the public payload has no field that could carry one.
     *
     * `needed` is deliberately NOT a fourth count: R7.4-TAC defines it as
     * GREATEST(0, open_slots - ongoing_donations), an expression over the other
     * two, so it is computed where the card is assembled rather than here.
     */
    public function scopeWithProgressCounts(Builder $query): Builder
    {
        return $query->withCount([
            'units as open_slots_count' => fn (Builder $query): Builder => $query
                ->where('status', RequestUnitStatus::Pending->value),
            'units as ready_units_count' => fn (Builder $query): Builder => $query
                ->where('status', RequestUnitStatus::OnSite->value),
            // B136: every donation the request asks for, whatever stage its slot is at; a cancelled slot is no longer asked.
            'units as total_slots_count' => fn (Builder $query): Builder => $query
                ->where('status', '!=', RequestUnitStatus::Cancelled->value),
            'ongoingAttempts as ongoing_donations_count',
        ]);
    }

    /**
     * R7.4's public donation feed: published requests still PENDING whose
     * blood type/Rh matches this donor's, or all of them when the donor is
     * untyped and compatibility cannot be evaluated.
     *
     * The feed is built from status, not from the progress card: a request
     * leaves the feed when it stops being PENDING and returns when a rejected
     * crossmatch puts it back, which is R7.4's "reappearing" requirement and is
     * why this filters on the request's own status column.
     *
     * Distance is deliberately absent, per the owner's decision: the feed is
     * "who needs my type", not "who is near me".
     */
    public function scopeInDonorFeedFor(Builder $query, ?string $bloodType, ?string $rhFactor): Builder
    {
        return $query
            ->published()
            // R3.1: donors are not pointed at a suspended facility's request.
            ->whereHas('fromBsfVerified', fn (Builder $facility): Builder => $facility->where('status', BsfStatus::Active))
            ->where('status', BloodRequestStatus::Pending->value)
            ->when($bloodType !== null, fn (Builder $query): Builder => $query
                ->where('blood_type', $bloodType)
                ->where('rh_factor', $rhFactor))
            ->orderByDesc('is_emergency')
            ->oldest('requested_at')
            ->oldest('id');
    }

    /**
     * R3.1: a request is linked to only while the facility that asked for it is active. An unverified facility's
     * request (a paper request) has no verified facility to be suspended.
     */
    /** The short reference a request goes by on a screen. */
    public function reference(): string
    {
        return ShortCode::of((string) $this->getKey());
    }

    public function requesterIsActive(): bool
    {
        return $this->from_verified_bsf_id === null
            || $this->fromBsfVerified?->status === BsfStatus::Active;
    }

    public function fromBsfUnverified(): BelongsTo
    {
        return $this->belongsTo(BsfUnverified::class, 'from_unverified_bsf_id');
    }

    public function fromBsfVerified(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'from_verified_bsf_id');
    }

    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'published_by');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'requested_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'updated_by');
    }
}
