<?php

namespace App\Models;

use App\Enums\PersonnelKind;
use App\Enums\ProfileBlockStatus;
use App\Support\PersonName;
use Carbon\CarbonInterface;
use Database\Factories\FacilityPersonnelFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person a facility names: a physician a blood request names as having ordered it, or one of the other personnel who did a
 * step of a donation (interview, examination, checkup, screening, collection). The facility keeps the two as separate lists.
 *
 * Most have no account, so this is not the account list. A person who does have one is linked to it, and then the account
 * supplies the name. Staff choose a person from the list, or add one there (last, first and middle name and a generational
 * suffix); the record of a step keeps the name as the list held it that day, and the id beside it is what lets one job find
 * everything a person did, for example to anonymize it when the retention period ends.
 */
class FacilityPersonnel extends Model
{
    /** @use HasFactory<FacilityPersonnelFactory> */
    use HasFactory;

    protected $table = 'facility_personnel';

    protected $fillable = [
        'bsf_verified_id',
        'kind',
        'last_name',
        'first_name',
        'middle_name',
        'suffix',
        'bsf_staff_account_id',
        'blocked_at',
        'created_by',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'kind' => PersonnelKind::class,
            'blocked_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // The parts are what is typed; the one-line name and the key are derived from them, so they cannot disagree.
        static::saving(function (self $person): void {
            $parts = PersonName::parts($person->last_name, $person->first_name, $person->middle_name, $person->suffix);

            $person->last_name = (string) $parts['last_name'];
            $person->first_name = $parts['first_name'];
            $person->middle_name = $parts['middle_name'];
            $person->suffix = $parts['suffix'];
            $person->name = PersonName::display($person->last_name, $person->first_name, $person->middle_name, $person->suffix);
            $person->identity_key = PersonName::key($person->last_name, $person->first_name, $person->middle_name, $person->suffix);
        });
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'bsf_verified_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'bsf_staff_account_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'created_by');
    }

    /** The blood requests this person is named on as the physician who ordered them. */
    public function physicianRequests(): HasMany
    {
        return $this->hasMany(BloodRequest::class, 'physician_personnel_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('blocked_at');
    }

    public function scopeForFacility(Builder $query, int|string $bsfVerifiedId): Builder
    {
        return $query->where('bsf_verified_id', $bsfVerifiedId);
    }

    public function scopeOfKind(Builder $query, PersonnelKind $kind): Builder
    {
        return $query->where('kind', $kind->value);
    }

    /**
     * How many records name this person: the steps of donations, whichever of the five fields they are in, and the
     * blood requests they are the physician of. Subqueries, so the roster page counts without loading them.
     *
     * With `$since`, only the records from then on: an attempt by when it started, a request by when it was made.
     * A long-time worker's total only grows, so the page counts a recent period by default.
     */
    public function scopeWithRecordCount(Builder $query, ?CarbonInterface $since = null): Builder
    {
        $named = collect(DonationAttempt::PERSONNEL_COLUMNS)
            ->map(fn (string $column): string => "{$column}_personnel_id = facility_personnel.id")
            ->implode(' or ');

        $attemptsSince = $since === null ? '' : ' and started_at >= ?';
        $requestsSince = $since === null ? '' : ' and requested_at >= ?';

        return $query->addSelect('facility_personnel.*')->selectRaw(
            "(select count(*) from donation_attempts where ({$named}){$attemptsSince}) + (select count(*) from blood_requests where physician_personnel_id = facility_personnel.id{$requestsSince}) as records_count",
            $since === null ? [] : [$since, $since],
        );
    }

    /** How many records name this person, from `$since` on, or all of them. */
    public function recordCount(?CarbonInterface $since = null): int
    {
        return (int) static::query()->whereKey($this->getKey())->withRecordCount($since)->value('records_count');
    }

    /** Where the person stands on the list, as it reads: Blocked, Profile blocked or Active. */
    public function standing(): string
    {
        return match (true) {
            $this->isBlocked() => 'Blocked',
            $this->isProfileBlocked() => 'Profile blocked',
            default => 'Active',
        };
    }

    /**
     * The person's own profile is blocked: they withdrew consent to being processed, so they
     * are not used. A suspended account is not this; suspension only limits access to the system.
     */
    public function isProfileBlocked(): bool
    {
        return $this->account?->user?->profile?->block_status === ProfileBlockStatus::Blocked;
    }

    /** An administrator has blocked the entry: the person is no longer suggested or accepted. */
    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    public function isPhysician(): bool
    {
        return $this->kind === PersonnelKind::Physician;
    }
}
