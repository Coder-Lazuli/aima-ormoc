<?php

namespace App\Models;

use App\Enums\ProfileBlockStatus;
use App\Support\NameSuffix;
use App\Support\PersonName;
use App\Support\PublicFileUrl;
use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory;

    protected $table = 'profiles';

    protected $fillable = [
        'profile_img',
        'last_name',
        'first_name',
        'middle_name',
        'suffix',
        'sex',
        'birthdate',
        'barangay_id',
        'block_status',
        'block_requested_at',
        'blocked_by',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'block_status' => ProfileBlockStatus::class,
            'block_requested_at' => 'datetime',
            'blocked_by' => 'string',
            'version' => 'integer',
        ];
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(BarangayRegistered::class, 'barangay_id');
    }

    /** The person's account, if they have one: users.profile_id is unique, so there is at most one. */
    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'profile_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'profile_id');
    }

    /** The person's donor record, if they have one: donors.profile_id is unique. */
    public function donor(): HasOne
    {
        return $this->hasOne(Donor::class, 'profile_id');
    }

    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(AppAdminAccount::class, 'blocked_by');
    }

    /**
     * The existing profile for a person's identity, if any: last name, first
     * name, middle name, suffix, sex and birthdate, case-insensitively, with a
     * NULL middle name or suffix treated the same as a blank one. Used wherever a
     * new profile could be created, because `profiles_identity_unique` cannot
     * guard this alone: it includes the nullable `suffix`, and MySQL treats NULLs
     * as distinct in a unique index, so two people with no suffix would never
     * collide.
     */
    public static function findByIdentity(?string $lastName, ?string $firstName, ?string $middleName, ?string $suffix, ?string $sex, ?string $birthdate): ?self
    {
        // A suffix that is not generational can never match a stored profile.
        if (blank($lastName) || blank($firstName) || blank($sex) || blank($birthdate) || ! NameSuffix::isValid($suffix)) {
            return null;
        }

        return static::query()
            ->where('last_name', PersonName::normalize($lastName))
            ->where('first_name', PersonName::normalize($firstName))
            ->whereRaw("COALESCE(middle_name, '') = ?", [(string) PersonName::normalize($middleName)])
            ->whereRaw("COALESCE(suffix, '') = ?", [(string) NameSuffix::normalize($suffix)])
            ->where('sex', $sex)
            ->whereDate('birthdate', Carbon::parse($birthdate)->toDateString())
            ->first();
    }

    /**
     * R1.1 (drafted, B153): every write of a name goes through PersonName, so the same person is one spelling, in capitals,
     * whoever typed it and wherever it was entered (a form, the mobile app, a seeder).
     */
    protected function lastName(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => PersonName::normalize($value));
    }

    protected function firstName(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => PersonName::normalize($value));
    }

    protected function middleName(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => PersonName::normalize($value));
    }

    /**
     * Every write goes through NameSuffix, so "Jr.", "Junior" and "II" are stored
     * as one spelling and the same person is not entered twice.
     */
    protected function suffix(): Attribute
    {
        return Attribute::set(fn (?string $value): ?string => NameSuffix::normalize($value));
    }

    /**
     * The profile picture to show: the stored photo when there is one (a path on
     * the `public` disk), otherwise the one default picture, the same for everyone.
     */
    protected function avatarUrl(): Attribute
    {
        return Attribute::get(fn (): string => filled($this->profile_img)
            ? PublicFileUrl::forRequest(Storage::disk('public')->url($this->profile_img))
            : self::defaultAvatarUrl());
    }

    /**
     * The default picture (public/images/avatars/default.svg), used when a
     * profile has no stored photo, whatever its sex.
     */
    public static function defaultAvatarUrl(): string
    {
        return asset('images/avatars/default.svg');
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): string => trim(implode(' ', array_filter([
            $this->first_name,
            $this->middle_name,
            $this->last_name,
            $this->suffix,
        ]))));
    }
}
