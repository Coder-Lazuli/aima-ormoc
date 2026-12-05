<?php

namespace App\Models;

use App\Enums\AccountRole;
use App\Enums\BsfStaffRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Audit extends Model
{
    protected $table = 'audits';

    public const UPDATED_AT = null;

    protected $fillable = [
        'actor_id',
        'actor_role',
        'is_system',
        'subject_type',
        'subject_id',
        'action_id',
        'description',
        'details',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'actor_id' => 'integer',
            'actor_role' => AccountRole::class,
            'is_system' => 'boolean',
            'subject_id' => 'integer',
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function action(): BelongsTo
    {
        return $this->belongsTo(AuditActionType::class, 'action_id');
    }

    public function subjectUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_id');
    }

    public function subjectFacility(): BelongsTo
    {
        return $this->belongsTo(BloodServiceFacility::class, 'subject_id');
    }

    public function subjectBsfVerified(): BelongsTo
    {
        return $this->belongsTo(BsfVerified::class, 'subject_id');
    }

    public function subjectBsfUnverified(): BelongsTo
    {
        return $this->belongsTo(BsfUnverified::class, 'subject_id');
    }

    public function subjectProfile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'subject_id');
    }

    /**
     * R7.2 — Ownership-based visibility, computed at query time (no stored grant).
     *
     * App admins see every row. Any other actor sees the rows they performed
     * and the rows where their own account appears as the subject. A facility
     * administrator additionally sees rows where their own facility itself is
     * the subject — never another staff member's account/security rows.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->appAdminAccount()->exists()) {
            return $query;
        }

        return $query
            ->where(fn (Builder $query): Builder => $this->whereActorAndPersonalSubjects($query, $user))
            ->orWhere(fn (Builder $query): Builder => $this->whereAdministeredFacilitySubjects($query, $user));
    }

    /**
     * The rows a person has: what they did and what was done about their account or profile - exactly the
     * slice R7.2 gives them to read, so an app administrator's view of their trail equals their own.
     */
    public function scopeInvolvingUser(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $query): Builder => $this->whereActorAndPersonalSubjects($query, $user));
    }

    /**
     * The rows about a facility: it is the subject under any of its records (the facility itself, its verified
     * record, its unverified record) - the rows R7.2 gives its administrator. What its staff did is not here: that
     * is their own account and security history, which R7.2 keeps from a facility administrator.
     */
    public function scopeAboutFacility(Builder $query, int $bsfId): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query
            ->where(fn (Builder $query): Builder => $query->where('subject_type', 'blood_service_facilities')->where('subject_id', $bsfId))
            ->orWhere(fn (Builder $query): Builder => $query->where('subject_type', 'bsf_verified')
                ->whereIn('subject_id', BsfVerified::query()->where('bsf_id', $bsfId)->select('id')))
            ->orWhere(fn (Builder $query): Builder => $query->where('subject_type', 'bsf_unverified')
                ->whereIn('subject_id', BsfUnverified::query()->where('bsf_id', $bsfId)->select('id'))));
    }

    private function whereActorAndPersonalSubjects(Builder $query, User $user): Builder
    {
        $query->where('actor_id', $user->id)
            ->orWhere(fn (Builder $query): Builder => $query
                ->where('subject_type', 'users')
                ->where('subject_id', $user->id));

        if ($user->profile_id !== null) {
            $query->orWhere(fn (Builder $query): Builder => $query
                ->where('subject_type', 'profiles')
                ->where('subject_id', $user->profile_id));
        }

        return $query;
    }

    private function whereAdministeredFacilitySubjects(Builder $query, User $user): Builder
    {
        $bsfVerifiedIds = BsfStaffAccount::query()
            ->where('user_id', $user->id)
            ->where('role', BsfStaffRole::Administrator->value)
            ->pluck('bsf_verified_id');

        if ($bsfVerifiedIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        $facilityIds = BsfVerified::query()
            ->whereIn('id', $bsfVerifiedIds)
            ->pluck('bsf_id');

        return $query
            ->where(fn (Builder $query): Builder => $query
                ->where('subject_type', 'bsf_verified')
                ->whereIn('subject_id', $bsfVerifiedIds))
            ->orWhere(fn (Builder $query): Builder => $query
                ->where('subject_type', 'blood_service_facilities')
                ->whereIn('subject_id', $facilityIds));
    }

    public function subjectSummary(): string
    {
        // Only int-keyed tables can appear as subjects (audits.subject_id is
        // int); uuid-keyed tables such as app_admin_accounts and
        // bsf_staff_accounts cannot.
        $subject = match ($this->subject_type) {
            'users' => $this->subjectUser !== null && $this->subjectUser->profile !== null
                ? $this->subjectUser->name
                : null,
            'blood_service_facilities' => $this->subjectFacility?->full_name,
            'bsf_verified' => $this->subjectBsfVerified?->display_name,
            'bsf_unverified' => $this->subjectBsfUnverified?->display_name,
            'profiles' => $this->subjectProfile?->full_name,
            default => null,
        };

        if (is_string($subject) && $subject !== '') {
            return $subject;
        }

        return match ($this->subject_type) {
            'users' => "User #{$this->subject_id}",
            'blood_service_facilities' => "Facility #{$this->subject_id}",
            'bsf_verified' => "Verified BSF #{$this->subject_id}",
            'bsf_unverified' => "Unverified BSF #{$this->subject_id}",
            'profiles' => "Profile #{$this->subject_id}",
            null => '—',
            default => "{$this->subject_type} #{$this->subject_id}",
        };
    }
}
