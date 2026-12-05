<?php

namespace App\Models;

use App\Enums\DonationAttemptStatus;
use App\Services\Drafts\FormDrafts;
use Database\Factories\DonationAttemptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DonationAttempt extends Model
{
    /** @use HasFactory<DonationAttemptFactory> */
    use HasFactory;

    protected $table = 'donation_attempts';

    /**
     * The columns that name the person who did a step. Each has a twin, `<column>_personnel_id`,
     * that points at the facility's roster; the column itself keeps the name as it was that day.
     */
    public const PERSONNEL_COLUMNS = [
        'interviewed_by',
        'examined_by',
        'checked_up_by',
        'screened_by',
        'collected_by',
    ];

    /**
     * The domain-log action that records each step, which names the person who did it. A name is kept only when the
     * step passes, so each column has exactly one action: the log of what a person did is the rows of these actions for
     * the attempts that name them (R3.8, R7.5).
     */
    public const PERSONNEL_STEP_ACTIONS = [
        'interviewed_by' => 'PASSED_INTERVIEW',
        'examined_by' => 'PASSED_PHYSICAL_EXAMINATION',
        'checked_up_by' => 'PASSED_CHECKUP',
        'screened_by' => 'PASSED_INITIAL_SCREENING',
        'collected_by' => 'DONATED',
    ];

    protected $fillable = [
        'donor_id',
        'from_blood_drive_id',
        'blood_bank_id',
        'request_id',
        'walkin_intended_bsf_id',
        'walkin_collection_path',
        'parental_consent',
        'walkin_blood_type',
        'walkin_rh_factor',
        'status',
        'interviewed_by',
        'interviewed_by_personnel_id',
        'blood_pressure_mmhg',
        'temperature_c',
        'pulse_rate_bpm',
        'weight_kg',
        'examined_by',
        'examined_by_personnel_id',
        'checked_up_by',
        'checked_up_by_personnel_id',
        'blood_type',
        'rh_factor',
        'hemoglobin',
        'screened_by',
        'screened_by_personnel_id',
        'collected_blood_id',
        'collected_by',
        'collected_by_personnel_id',
        'collected_unit_timeline_id',
        'outcome_notes',
        'started_at',
        'ended_at',
        'created_at',
        'created_by',
        'updated_at',
        'updated_by',
        'version',
    ];

    /**
     * R8.4: what staff had entered for a stage of this attempt but not recorded is no longer wanted once the attempt moves on,
     * whoever moved it: the stage was recorded, or it ended.
     */
    protected static function booted(): void
    {
        static::saved(function (self $attempt): void {
            if (! $attempt->wasRecentlyCreated && $attempt->wasChanged('status')) {
                app(FormDrafts::class)->discardForPrefix('record-stage:'.$attempt->getKey().':');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => DonationAttemptStatus::class,
            'parental_consent' => 'boolean',
            'temperature_c' => 'decimal:1',
            'pulse_rate_bpm' => 'integer',
            'weight_kg' => 'decimal:2',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function donor(): BelongsTo
    {
        return $this->belongsTo(Donor::class);
    }

    public function bloodBank(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'blood_bank_id');
    }

    public function timeline(): HasMany
    {
        return $this->hasMany(DonationAttemptTimeline::class);
    }

    /**
     * R4.1: the attempt is bound to the request as a whole, never to a single
     * slot. Which slot(s) it ends up fulfilling is resolved at collection
     * (R4.2.1) and, if processed, after processing (R4.2.2).
     */
    public function bloodDrive(): BelongsTo
    {
        return $this->belongsTo(BloodDrive::class, 'from_blood_drive_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(BloodRequest::class, 'request_id');
    }

    public function isWalkIn(): bool
    {
        return $this->request_id === null;
    }

    public function walkinIntendedBsf(): BelongsTo
    {
        return $this->belongsTo(BloodServiceFacility::class, 'walkin_intended_bsf_id');
    }

    public function collectedBlood(): BelongsTo
    {
        return $this->belongsTo(BloodUnit::class, 'collected_blood_id');
    }

    /**
     * R4.1 UI note: every unit this attempt produced - the collected whole-blood
     * unit plus anything derived from it. Resolved through the root's
     * write-once root_id rather than a parent walk, so a component
     * split several levels deep is still surfaced.
     */
    public function producedUnits(): HasMany
    {
        return $this->hasMany(BloodUnit::class, 'root_id', 'collected_blood_id')
            ->orderBy('collection')
            ->orderBy('serial_number');
    }

    public function collectedUnitTimeline(): BelongsTo
    {
        return $this->belongsTo(BloodUnitTimeline::class, 'collected_unit_timeline_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'updated_by');
    }
}
