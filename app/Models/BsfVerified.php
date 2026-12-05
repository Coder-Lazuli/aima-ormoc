<?php

namespace App\Models;

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Forms\Components\ScheduleEditor;
use App\Models\Concerns\HasSharedDisplayName;
use App\Support\BarangayReference;
use App\Support\CurrentUser;
use App\Support\PublicFileUrl;
use Database\Factories\BsfVerifiedFactory;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class BsfVerified extends Model implements HasAvatar, HasName
{
    /** @use HasFactory<BsfVerifiedFactory> */
    use HasFactory, HasSharedDisplayName;

    protected $table = 'bsf_verified';

    protected $fillable = [
        'bsf_id',
        'kind',
        'status',
        'scarcity_configured',
        'logo_img',
        'display_name',
        'slug',
        'barangay_id',
        'latitude',
        'longitude',
        'complete_address',
        'work_days_and_hrs',
        'donation_days_and_hrs',
        'created_by',
        'created_at',
        'updated_by',
        'updated_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'kind' => BsfKind::class,
            'status' => BsfStatus::class,
            'scarcity_configured' => 'boolean',
            'work_days_and_hrs' => 'array',
            'donation_days_and_hrs' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $verified): void {
            $verified->deriveBarangayFromPin();

            $verified->orderScheduleByWeekday();

            // Blood stations cannot record donations, so they have no donation hours.
            if ($verified->kind === BsfKind::BloodStation) {
                $verified->donation_days_and_hrs = null;
            }
        });

        static::creating(function (self $verified): void {
            $verified->created_by ??= CurrentUser::resolve()?->appAdminAccount?->id;
            $verified->updated_by ??= CurrentUser::id();
            $verified->status ??= BsfStatus::Active;
            $verified->version ??= 1;
            $verified->slug ??= static::generateUniqueSlug(
                $verified->display_name ?: $verified->fullName ?: 'facility',
            );
            $verified->setOperationalDefaults();
        });

        static::updating(function (self $verified): void {
            $verified->updated_by = CurrentUser::id();
        });

        static::deleted(function (self $verified): void {
            $verified->bsf()->delete();
        });
    }

    public function bsf(): BelongsTo
    {
        return $this->belongsTo(BloodServiceFacility::class, 'bsf_id');
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(BarangayRegistered::class, 'barangay_id');
    }

    /** R3.1: the facility's most recent decommission, which the Decommissioned list shows the state of. */
    public function latestDecommission(): HasOne
    {
        return $this->hasOne(FacilityDecommission::class, 'bsf_verified_id')->latestOfMany('id');
    }

    public function scarcitySetting(): HasOne
    {
        return $this->hasOne(BsfScarcitySetting::class, 'bsf_verified_id');
    }

    public function staffAccounts(): HasMany
    {
        return $this->hasMany(BsfStaffAccount::class, 'bsf_verified_id');
    }

    /** R3.7: the contacts shown to the public. */
    public function contacts(): HasMany
    {
        return $this->hasMany(BsfContact::class, 'bsf_verified_id');
    }

    /** R3.1: whether a typed name is this facility's, for the confirmations that ask the admin to type it (case and edge spaces ignored). */
    public function confirmsName(string $typed): bool
    {
        return mb_strtolower(trim($typed)) === mb_strtolower(trim((string) $this->display_name));
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public static function generateUniqueSlug(string $source, int|string|null $ignoreId = null): string
    {
        $base = Str::slug($source) ?: 'facility';
        $slug = $base;
        $suffix = 2;

        while (static::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }

    public function getFilamentName(): string
    {
        $name = $this->display_name ?: $this->fullName;

        return $name === null || $name === '' ? 'Facility' : (string) $name;
    }

    /** The facility panel's sidebar shows this beside the name; with no logo, Filament draws the initials. */
    public function getFilamentAvatarUrl(): ?string
    {
        return $this->logoUrl;
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->bsf?->full_name);
    }

    /** The logo's URL as the browser should ask for it, or null when none was uploaded. */
    protected function logoUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->logo_img === null || $this->logo_img === ''
            ? null
            : PublicFileUrl::forRequest(Storage::disk('public')->url($this->logo_img)));
    }

    /** Up to two capitals from the display name, for a card with no logo. */
    public function initials(): string
    {
        return self::initialsOf((string) $this->getFilamentName());
    }

    /** The same two capitals for a name that has no facility record behind it (an unverified facility). */
    public static function initialsOf(string $name): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return mb_strtoupper(collect($words)->take(2)->map(fn (string $word): string => mb_substr($word, 0, 1))->implode(''));
    }

    protected function address(): Attribute
    {
        return Attribute::get(function (): ?string {
            $names = array_filter([
                $this->barangay?->name,
                $this->barangay?->cityMunicipality?->name,
                $this->barangay?->cityMunicipality?->province?->name,
            ]);

            return $names === [] ? null : implode(', ', $names);
        });
    }

    /**
     * Operating-hours rows are kept in weekday order (Sunday first), whatever
     * order they were entered or edited in.
     */
    private function orderScheduleByWeekday(): void
    {
        foreach (['work_days_and_hrs', 'donation_days_and_hrs'] as $column) {
            $rows = $this->{$column};

            if (is_array($rows) && count($rows) > 1) {
                $this->{$column} = ScheduleEditor::inWeekOrder($rows);
            }
        }
    }

    /**
     * R3.6: a facility's barangay is derived from its pin, not chosen. Runs when
     * the pin is new or moved, and only fills in a barangay nobody set
     * explicitly in the same save. The barangay's reference rows are created on
     * demand (R2.8).
     */
    private function deriveBarangayFromPin(): void
    {
        if ($this->latitude === null || $this->longitude === null) {
            return;
        }

        $pinChanged = ! $this->exists || $this->isDirty(['latitude', 'longitude']);
        $barangaySetExplicitly = $this->exists ? $this->isDirty('barangay_id') : $this->barangay_id !== null;

        if (! $pinChanged || $barangaySetExplicitly) {
            return;
        }

        $this->barangay_id = BarangayReference::register(
            BarangayReference::nearest((float) $this->latitude, (float) $this->longitude),
        )->id;
    }

    private function setOperationalDefaults(): void
    {
        $barangay = auth()->user()?->profile?->barangay;

        $this->barangay_id ??= $barangay?->id;
        $this->latitude ??= $barangay?->latitude;
        $this->longitude ??= $barangay?->longitude;
        $this->complete_address ??= '';
        $this->work_days_and_hrs ??= [];
    }
}
