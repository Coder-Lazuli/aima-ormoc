<?php

namespace App\Models;

use App\Enums\ContactKind;
use App\Services\AuditService;
use App\Services\Users\UserVerification;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contact extends Model
{
    /** @use HasFactory<ContactFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'contact',
        'kind',
        'claim_otp',
        'claim_otp_expiry',
        'claiming_user_id',
        'user_claimed_at',
        'verified_at',
        'otp_resend_count',
        'failed_attempts',
        'notify',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ContactKind::class,
            'claim_otp_expiry' => 'datetime',
            'user_claimed_at' => 'datetime',
            'verified_at' => 'datetime',
            'notify' => 'boolean',
        ];
    }

    /**
     * R1.21: whether a person is verified follows their contacts, so every change to a
     * contact's verification or owner brings both the new and the previous owner up to date.
     */
    protected static function booted(): void
    {
        static::saved(function (Contact $contact): void {
            // A row just created has no recorded changes, but it still sets an owner and a verification.
            if (! $contact->wasRecentlyCreated && ! $contact->wasChanged(['claiming_user_id', 'verified_at'])) {
                return;
            }

            // R1.3, R4.5: once a contact is verified to a user, no donor holds a claim on it.
            if ($contact->wasChanged('verified_at') && $contact->verified_at !== null) {
                $contact->releaseDonorClaims('verified to a user');
            }

            $verification = app(UserVerification::class);

            $verification->sync($contact->claiming_user_id);

            if ($contact->wasChanged('claiming_user_id')) {
                $verification->sync($contact->getOriginal('claiming_user_id'));
            }
        });

        static::deleted(fn (Contact $contact) => app(UserVerification::class)->sync($contact->claiming_user_id));
    }

    /**
     * Remove every donor's claim on this contact, auditing each (R4.5): a contact verified to a
     * user, or handed to the donor's own account, is no longer the donor record's. The rows are
     * deleted, not kept as history.
     */
    public function releaseDonorClaims(string $why): void
    {
        $this->donorClaims()->get()->each(fn (DonorClaimedContact $claim) => $this->endClaim($claim, $why));
    }

    /** Remove one donor's claim on this contact, auditing it. */
    public function releaseDonorClaimOf(int $donorId, string $why, ?User $actor = null, ?string $actorRole = null): void
    {
        $this->donorClaims()->where('donor_id', $donorId)->get()->each(fn (DonorClaimedContact $claim) => $this->endClaim($claim, $why, $actor, $actorRole));
    }

    private function endClaim(DonorClaimedContact $claim, string $why, ?User $actor = null, ?string $actorRole = null): void
    {
        $claim->delete();

        app(AuditService::class)->record(
            code: 'DONOR_CONTACT_UNCLAIMED',
            subjectType: 'donors',
            subjectId: $claim->donor_id,
            description: "Donor's claim on {$this->kind->getLabel()} {$this->contact} ended: {$why}",
            details: ['contact_id' => $this->getKey(), 'kind' => $this->kind->value],
            actor: $actor,
            actorRole: $actorRole,
            isSystem: $actor === null,
        );
    }

    /**
     * How early this contact comes when listing a person's contacts, best way to reach first: a
     * verified number (0), a verified email (1), an unverified number (2), an unverified email (3).
     */
    public function reachPriority(): int
    {
        $phone = $this->kind === ContactKind::PhoneNumber;

        return $this->verified_at !== null
            ? ($phone ? 0 : 1)
            : ($phone ? 2 : 3);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claiming_user_id');
    }

    public function donorClaims(): HasMany
    {
        return $this->hasMany(DonorClaimedContact::class, 'contact_id');
    }

    /**
     * Look up a contact row by its raw value (email or phone). Callers are
     * responsible for trimming the value first.
     *
     * @param  Builder<Contact>  $query
     * @return Builder<Contact>
     */
    public function scopeByValue(Builder $query, string $contactValue): Builder
    {
        return $query->where('contact', $contactValue);
    }
}
