<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * R6.4: the groups of operational notices a donor can switch off. Account and security notices are not in any group,
 * so they cannot be switched off.
 */
enum DonorNotificationGroup: string implements HasLabel
{
    case Eligibility = 'ELIGIBILITY';
    case BloodRequests = 'BLOOD_REQUESTS';
    case DriveAnnouncements = 'DRIVE_ANNOUNCEMENTS';
    case DriveChanges = 'DRIVE_CHANGES';

    public function getLabel(): string
    {
        return match ($this) {
            self::Eligibility => 'Eligibility reminders',
            self::BloodRequests => 'Blood requests',
            self::DriveAnnouncements => 'Drive announcements',
            self::DriveChanges => 'Drive changes',
        };
    }

    /** What the donor is switching off, in their words. */
    public function description(): string
    {
        return match ($this) {
            self::Eligibility => 'A reminder the day before you can donate again.',
            self::BloodRequests => 'A published request that needs your blood type.',
            self::DriveAnnouncements => 'A blood drive you can attend, when it is announced and the evening before.',
            self::DriveChanges => 'A blood drive that is rescheduled, cancelled or back on. If you marked yourself willing, you still hear about changes to that drive.',
        };
    }

    /** @return list<string> the notification type codes in the group */
    public function codes(): array
    {
        return match ($this) {
            self::Eligibility => ['DONATION_ELIGIBLE'],
            self::BloodRequests => ['BLOOD_REQUEST_MATCH'],
            self::DriveAnnouncements => ['DRIVE_REMINDER'],
            self::DriveChanges => ['DRIVE_RESCHEDULED', 'DRIVE_CANCELLED', 'DRIVE_CANCELLATION_REVERTED'],
        };
    }
}
