<?php

namespace App\Models;

use App\Enums\BloodUnitAction;
use App\Support\PersonName;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * R5.6 (drafted, B166): a patient a facility names on its own blood requests. The list is the facility's alone and is never shared
 * (R7.4): no other facility, and no network list, reads it. A patient is told apart by the four name parts, the sex and the
 * birthdate together, so two people with one name are two patients; staff choose a patient from the list, or add one there.
 *
 * A request keeps the patient's name as text beside the id, as the records of a donation step do for the people who did them, and the
 * id is what lets one job find everything a patient is named on, for example to anonymize it when the retention period ends.
 */
class Patient extends Model
{
    protected $table = 'patients';

    protected $fillable = [
        'bsf_verified_id',
        'last_name',
        'first_name',
        'middle_name',
        'suffix',
        'sex',
        'birthdate',
        'blood_type',
        'rh_factor',
        'blocked_at',
        'created_by',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'birthdate' => 'date',
            'blocked_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // The parts are what is typed; the one-line name and the key are derived from them, so they cannot disagree.
        static::saving(function (self $patient): void {
            $parts = PersonName::parts($patient->last_name, $patient->first_name, $patient->middle_name, $patient->suffix);

            $patient->last_name = (string) $parts['last_name'];
            $patient->first_name = (string) $parts['first_name'];
            $patient->middle_name = $parts['middle_name'];
            $patient->suffix = $parts['suffix'];
            $patient->name = PersonName::display($patient->last_name, $patient->first_name, $patient->middle_name, $patient->suffix);
            $patient->identity_key = self::keyFor($patient->last_name, $patient->first_name, $patient->middle_name, $patient->suffix, (string) $patient->sex, $patient->birthdate);
        });
    }

    /** What makes two entries one patient: the name key of the four parts, the sex and the birthdate. */
    public static function keyFor(?string $last, ?string $first, ?string $middle, ?string $suffix, string $sex, mixed $birthdate): string
    {
        return PersonName::key($last, $first, $middle, $suffix).'|'.mb_strtolower($sex).'|'.Carbon::parse($birthdate)->toDateString();
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'bsf_verified_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(BsfStaffAccount::class, 'created_by');
    }

    /** The facility's own requests that name this patient. */
    public function requests(): HasMany
    {
        return $this->hasMany(BloodRequest::class, 'patient_id');
    }

    /** The crossmatch results recorded for this patient (R4.2.5), on the unit timelines of the units tested. */
    public function crossmatches(): HasMany
    {
        return $this->hasMany(BloodUnitTimeline::class, 'patient_id')
            ->whereIn('action', [BloodUnitAction::PassedCrossmatching->value, BloodUnitAction::FailedCrossmatching->value]);
    }

    /** How many of the facility's requests name this patient, from `$since` on (by when the request was made), or all of them. */
    public function requestCount(?CarbonInterface $since = null): int
    {
        return $this->requests()->when($since !== null, fn (Builder $query) => $query->where('requested_at', '>=', $since))->count();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('blocked_at');
    }

    public function scopeForFacility(Builder $query, int|string $bsfVerifiedId): Builder
    {
        return $query->where('bsf_verified_id', $bsfVerifiedId);
    }

    /** The patient as a picker offers them: the name, the sex and the birthdate, which tell two people of one name apart. */
    public function label(): string
    {
        return $this->name.' · '.($this->sex === 'FEMALE' ? 'F' : 'M').' · '.$this->birthdate->format('j M Y');
    }

    /** The patient's blood type as a bag label reads it ("O+"), or null while no request has given one. */
    public function bloodType(): ?string
    {
        return $this->blood_type === null ? null : $this->blood_type.($this->rh_factor === 'POSITIVE' ? '+' : '-');
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    public function standing(): string
    {
        return $this->isBlocked() ? 'Blocked' : 'Active';
    }
}
