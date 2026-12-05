<?php

namespace App\Models;

use App\Enums\BsfStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser, HasAvatar, HasName, HasTenants, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'profile_id',
        'password',
        'require_pw_change',
        'activation_pending',
        'status',
        'termsconditions_consented',
        'verified_at',
        'created_at',
        'updated_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $appends = [
        'name',
        'email',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => UserStatus::class,
            'require_pw_change' => 'boolean',
            'activation_pending' => 'boolean',
            'termsconditions_consented' => 'boolean',
            'verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'profile_id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class, 'claiming_user_id');
    }

    public function emailContact(): HasOne
    {
        return $this->hasOne(Contact::class, 'claiming_user_id')
            ->where('kind', 'EMAIL');
    }

    public function donor(): HasOne
    {
        return $this->hasOne(Donor::class, 'profile_id', 'profile_id');
    }

    public function appAdminAccount(): HasOne
    {
        return $this->hasOne(AppAdminAccount::class);
    }

    public function bsfStaffAccount(): HasOne
    {
        return $this->hasOne(BsfStaffAccount::class);
    }

    public function donorAccount(): HasOne
    {
        return $this->hasOne(DonorAccount::class);
    }

    public function trustedDevices(): HasMany
    {
        return $this->hasMany(UserTrustedDevice::class);
    }

    /**
     * R1.8, R1.9: sign the person out of the mobile app on their devices, because their password has changed or been
     * reset. A device stays trusted (R1.6); it only has to sign in again, with the new password.
     *
     * @param  int|null  $exceptTokenId  the session making the change, which stays signed in
     */
    public function endAppSessions(?int $exceptTokenId = null): void
    {
        $sessions = $this->tokens()
            ->when($exceptTokenId !== null, fn ($tokens) => $tokens->where('id', '!=', $exceptTokenId));

        // R6.1: a phone that is signed out is not pushed to.
        $this->pushTokens()->whereIn('device_id', (clone $sessions)->whereNotNull('device_id')->pluck('device_id'))->delete();

        $sessions->delete();
    }

    /** R6.1: where to push for the phones this person is signed in on. */
    public function pushTokens(): HasMany
    {
        return $this->hasMany(UserPushToken::class);
    }

    /** R6.1 (B176): where to push for the browsers this person turned push on in. */
    public function webPushSubscriptions(): HasMany
    {
        return $this->hasMany(UserWebPushSubscription::class);
    }

    public function loginOtpChallenges(): HasMany
    {
        return $this->hasMany(LoginOtpChallenge::class);
    }

    public function notificationAudience(): HasMany
    {
        return $this->hasMany(NotificationAudience::class);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return match ($panel->getId()) {
            'admin' => $this->appAdminAccount?->suspended === false,
            'facility' => $this->bsfStaffAccount?->suspended === false
                && $this->bsfStaffAccount?->bsfVerified?->status === BsfStatus::Active,
            // R2.1: a deactivated or suspended donor has no panel to enter.
            'donor' => in_array($this->donorAccount?->active_status, [DonorAccountStatus::Active, DonorAccountStatus::Deactivated], true),
            default => false,
        };
    }

    /**
     * @return array<int, BsfVerified> | Collection<int, BsfVerified>
     */
    public function getTenants(Panel $panel): array|Collection
    {
        // The donor panel is not tenant-scoped: a donor belongs to no facility,
        // so there is no facility to scope to. Returning an empty list (rather
        // than null) is what Filament expects for a panel with no tenancy.
        if ($panel->getId() !== 'facility') {
            return [];
        }

        $staffAccount = $this->bsfStaffAccount;

        if ($staffAccount === null || $staffAccount->suspended) {
            return [];
        }

        $tenant = $staffAccount->bsfVerified;

        if ($tenant === null || $tenant->status !== BsfStatus::Active) {
            return [];
        }

        return [$tenant];
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof BsfVerified
            && $tenant->status === BsfStatus::Active
            && $this->bsfStaffAccount?->suspended === false
            && $this->bsfStaffAccount?->bsfVerified?->is($tenant);
    }

    public function hasVerifiedEmail(): bool
    {
        return ! is_null($this->verified_at);
    }

    public function markEmailAsVerified(): bool
    {
        return $this->forceFill([
            'verified_at' => $this->freshTimestamp(),
        ])->save();
    }

    public function getEmailForVerification(): string
    {
        return (string) $this->email;
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmail);
    }

    /**
     * The panel's user menu shows the profile picture: the stored photo, or the
     * default silhouette for the profile's sex.
     */
    public function getFilamentAvatarUrl(): ?string
    {
        return $this->profile?->avatar_url;
    }

    public function getFilamentName(): string
    {
        $profile = $this->profile;

        if ($profile === null) {
            return (string) ($this->getKey() ?? 'User');
        }

        return trim(implode(' ', array_filter([
            $profile->first_name,
            $profile->middle_name,
            $profile->last_name,
            $profile->suffix,
        ])));
    }

    protected function name(): Attribute
    {
        return Attribute::get(fn (): string => $this->getFilamentName());
    }

    protected function email(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->emailContact?->contact);
    }
}
