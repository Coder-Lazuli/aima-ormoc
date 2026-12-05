<?php

namespace App\Services\Push;

use App\Enums\AccountRole;
use App\Filament\Donor\Pages\Notifications as DonorNotifications;
use App\Filament\Facility\Pages\Notifications as FacilityNotifications;
use App\Filament\Pages\Notifications as AdminNotifications;
use App\Models\NotificationAudience;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;

/**
 * R6.1 (B176, B178): the panels a browser can be pushed to, one subscription each. One person can hold a donor, a facility staff and
 * an app administrator account, and they share a browser; each panel's own sign-in, sign-out and notice list decide its pushes, so a
 * browser is subscribed per panel, never per person.
 */
enum PushPanel: string
{
    case Donor = 'donor';
    case Facility = 'facility';
    case Admin = 'admin';

    /** The panel a notice addressed to this role is shown on; null for every role, which each panel shows. */
    public static function forRole(AccountRole $role): ?self
    {
        return match ($role) {
            AccountRole::Donor => self::Donor,
            AccountRole::AppAdministrator => self::Admin,
            AccountRole::BloodBankAdministrator, AccountRole::BloodBankStaff, AccountRole::BloodStationAdministrator, AccountRole::BloodStationStaff => self::Facility,
            AccountRole::All => null,
        };
    }

    /** The panel a sign-out of this authentication guard leaves. */
    public static function forGuard(string $guard): ?self
    {
        return match ($guard) {
            'donor' => self::Donor,
            'facility' => self::Facility,
            'web' => self::Admin,
            default => null,
        };
    }

    public static function current(): ?self
    {
        return self::tryFrom((string) Filament::getCurrentPanel()?->getId());
    }

    public function guard(): string
    {
        return match ($this) {
            self::Donor => 'donor',
            self::Facility => 'facility',
            self::Admin => 'web',
        };
    }

    /** The notices this panel's list shows the user, as the bell does: the push is for what the list shows and the user has not read. */
    public function inbox(User $user): Builder
    {
        return match ($this) {
            self::Donor => NotificationAudience::query()->forDonorInbox($user),
            default => NotificationAudience::query()->forUser($user)->forStaffPanel($this->value)->withActiveType(),
        };
    }

    /** Whether the user may still enter the panel (a suspended staff account or facility is not told of anything). */
    public function admits(User $user): bool
    {
        return $this === self::Donor || $user->canAccessPanel(Filament::getPanel($this->value));
    }

    /** The path of the panel's Notifications page, which a click on a push opens; null when the user has nowhere to go in this panel. */
    public function notificationsPath(User $user): ?string
    {
        $url = match ($this) {
            self::Donor => DonorNotifications::getUrl(panel: 'donor'),
            self::Admin => AdminNotifications::getUrl(panel: 'admin'),
            self::Facility => ($tenant = $user->bsfStaffAccount?->bsfVerified) === null
                ? null
                : FacilityNotifications::getUrl(panel: 'facility', tenant: $tenant),
        };

        return $url === null ? null : (parse_url($url, PHP_URL_PATH) ?: '/');
    }
}
