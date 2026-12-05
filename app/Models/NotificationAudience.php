<?php

namespace App\Models;

use App\Enums\AccountRole;
use App\Enums\NotificationCategory;
use App\Enums\ProfileBlockStatus;
use App\Support\Label;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\DatabaseNotification;

class NotificationAudience extends DatabaseNotification
{
    protected $table = 'notification_audience';

    protected $keyType = 'int';

    public $incrementing = true;

    public $timestamps = false;

    protected $casts = [
        'read' => 'boolean',
        'dismissed_at' => 'datetime',
        'role' => AccountRole::class,
    ];

    public function scopeForUser(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->getKey());
    }

    /**
     * R6.1 (B170): the notices a staff or administrator panel shows. One person can hold both a facility staff account and an app
     * administrator account, and each notice is addressed to one of those roles (or to all of them), so a panel shows its own role's
     * notices and the ones for every role, never the other panel's: they lead to pages that panel cannot open.
     */
    public function scopeForStaffPanel(Builder $query, ?string $panelId): Builder
    {
        $roles = match ($panelId) {
            'admin' => [AccountRole::AppAdministrator],
            'facility' => [AccountRole::BloodBankAdministrator, AccountRole::BloodBankStaff, AccountRole::BloodStationAdministrator, AccountRole::BloodStationStaff],
            default => null,
        };

        return $roles === null ? $query : $query->whereIn('notification_audience.role', [...$roles, AccountRole::All]);
    }

    /**
     * The donor's inbox as the donor panel shows it: this user's notices of an active type, addressed to the donor role
     * or security notices for every role, after the account gates clear. The donor API reads it too, so a user who also
     * holds staff access does not see the staff role's notices in the donor app.
     */
    public function scopeForDonorInbox(Builder $query, User $user): Builder
    {
        return $query->forUser($user)->withActiveType()->forDonorPanel()->whereNull('notification_audience.dismissed_at');
    }

    /**
     * R6.1, R6.3: what Delete does to receipts already limited to the person's own. A donor's are hidden from their inbox
     * and stay in the table, because the eligibility reminder's quiet period counts them; a staff member's are removed.
     *
     * @param  Builder<self>  $receipts
     */
    public static function dismiss(Builder $receipts, bool $donor): void
    {
        $donor
            ? $receipts->update(['dismissed_at' => now()])
            : $receipts->delete();
    }

    /** Newest first by when the notice was created, then by when it was filed: the order the bell shows. */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query
            ->join('notifications', 'notifications.id', '=', 'notification_audience.notification_id')
            ->select('notification_audience.*')
            ->orderByDesc('notifications.created_at')
            ->orderByDesc('notification_audience.id');
    }

    /** Donor notices and account-wide security notices, after the donor's account gates clear. */
    public function scopeForDonorPanel(Builder $query): Builder
    {
        return $query
            ->where(function (Builder $audience): void {
                $audience->where('role', AccountRole::Donor)
                    ->orWhere(function (Builder $security): void {
                        $security->where('role', AccountRole::All)
                            ->whereHas('notification.type', fn (Builder $type): Builder => $type
                                ->where('category', NotificationCategory::Security));
                    });
            })
            ->whereHas('user', fn (Builder $user): Builder => $user
                ->where('termsconditions_consented', true)
                ->where('require_pw_change', false))
            ->whereHas('user.donorAccount', fn (Builder $account): Builder => $account->active())
            ->whereHas('user.profile', fn (Builder $profile): Builder => $profile
                ->where('block_status', ProfileBlockStatus::Active));
    }

    public function scopeRead(Builder $query): Builder
    {
        return $query->where('read', true);
    }

    public function scopeUnread(Builder $query): Builder
    {
        return $query->where('read', false);
    }

    public function scopeWithActiveType(Builder $query): Builder
    {
        return $query->whereHas('notification', function (Builder $query): void {
            $query->whereHas('type', function (Builder $query): void {
                $query->where('active', true);
            });
        });
    }

    public static function unreadCountFor(User $user): int
    {
        return static::query()
            ->forUser($user)
            ->unread()
            ->withActiveType()
            ->count();
    }

    public function read(): bool
    {
        return (bool) $this->read;
    }

    public function unread(): bool
    {
        return ! $this->read();
    }

    public function markAsRead(): void
    {
        if (! $this->read()) {
            $this->forceFill(['read' => true])->save();
        }
    }

    public function markAsUnread(): void
    {
        if ($this->read()) {
            $this->forceFill(['read' => false])->save();
        }
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class, 'notification_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function data(): Attribute
    {
        return Attribute::get(function (): array {
            $type = $this->notificationType();
            $title = filled($type?->description)
                ? $type->description
                : Label::of((string) $type?->code ?: 'Notification');
            $payload = $this->notification?->notification ?? [];
            $message = $payload['message'] ?? $payload['body'] ?? null;
            $body = filled($message) && is_scalar($message)
                ? (string) $message
                : $title;
            $isSecurity = $type?->category === NotificationCategory::Security;

            return [
                'format' => 'filament',
                'duration' => 'persistent',
                'title' => $title,
                'body' => $body,
                'status' => $isSecurity ? 'danger' : 'info',
                'color' => $isSecurity ? 'danger' : 'info',
                'icon' => $isSecurity ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-bell',
                'iconColor' => $isSecurity ? 'danger' : 'info',
            ];
        });
    }

    protected function createdAt(): Attribute
    {
        return Attribute::get(fn () => $this->notification?->created_at);
    }

    protected function notificationType(): ?NotificationType
    {
        $notification = $this->notification;

        if ($notification === null) {
            return null;
        }

        return $notification->relationLoaded('type')
            ? $notification->getRelation('type')
            : $notification->type()->first();
    }
}
