<?php

use App\Enums\NotificationCategory;
use App\Models\NotificationType;
use Database\Seeders\NotificationTypeSeeder;

it('seeds the complete Appendix B code and category map', function (): void {
    (new NotificationTypeSeeder)->run();
    $expected = [
        'APP_ADMIN_ACCOUNT_REACTIVATED' => NotificationCategory::Security,
        'APP_ADMIN_ACCOUNT_SUSPENDED' => NotificationCategory::Security,
        'BLOOD_REQUEST_MATCH' => NotificationCategory::Operational,
        'BSF_STAFF_ACCOUNT_REACTIVATED' => NotificationCategory::Security,
        'BSF_STAFF_ACCOUNT_SUSPENDED' => NotificationCategory::Security,
        'BSF_STAFF_FACILITY_CHANGED' => NotificationCategory::Security,
        'BSF_STAFF_ROLE_CHANGED' => NotificationCategory::Security,
        'CONTACT_ADDED' => NotificationCategory::Security,
        'CONTACT_RELEASED' => NotificationCategory::Security,
        'CONTACT_UNCLAIMED' => NotificationCategory::Security,
        'DEVICE_TRUSTED' => NotificationCategory::Security,
        'DONATION_ELIGIBLE' => NotificationCategory::Operational,
        'DONOR_ACCOUNT_REACTIVATED' => NotificationCategory::Security,
        'DONOR_ACCOUNT_SUSPENDED' => NotificationCategory::Security,
        'DRIVE_CANCELLATION_REVERTED' => NotificationCategory::Operational,
        'DRIVE_CANCELLED' => NotificationCategory::Operational,
        'DRIVE_PARTNER_ACCEPTED' => NotificationCategory::Operational,
        'DRIVE_PARTNER_DECLINED' => NotificationCategory::Operational,
        'DRIVE_PARTNER_INVITATION_CANCELLED' => NotificationCategory::Operational,
        'DRIVE_PARTNER_INVITED' => NotificationCategory::Operational,
        'DRIVE_PARTNER_WITHDRAWN' => NotificationCategory::Operational,
        'DRIVE_REMINDER' => NotificationCategory::Operational,
        'DRIVE_RESCHEDULED' => NotificationCategory::Operational,
        'FACILITY_CONTACT_REVOKED' => NotificationCategory::Security,
        'FACILITY_DECOMMISSION_FINISHED' => NotificationCategory::Operational,
        'FACILITY_DECOMMISSION_STOPPED' => NotificationCategory::Security,
        'FACILITY_DECOMMISSIONED' => NotificationCategory::Security,
        'FACILITY_KIND_CHANGED' => NotificationCategory::Operational,
        'FACILITY_REACTIVATED' => NotificationCategory::Security,
        'FACILITY_SUSPENDED' => NotificationCategory::Security,
        'INCOMING_UNIT_REJECTED' => NotificationCategory::Operational,
        'INCOMING_UNIT_RESERVED' => NotificationCategory::Operational,
        'INCOMING_UNIT_WITHDRAWN' => NotificationCategory::Operational,
        'PASSWORD_CHANGED' => NotificationCategory::Security,
        'PASSWORD_RESET_COMPLETED' => NotificationCategory::Security,
        'PROFILE_BLOCKED' => NotificationCategory::Security,
        'PROFILE_UNBLOCKED' => NotificationCategory::Security,
        'UNMASK_REQUESTED' => NotificationCategory::Security,
    ];

    $actual = NotificationType::query()
        ->orderBy('code')
        ->pluck('category', 'code')
        ->all();

    expect($actual)->toBe($expected)
        ->and(NotificationType::query()->where('active', true)->count())->toBe(38);
});

it('does not duplicate codes when the seeder runs again', function (): void {
    (new NotificationTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    expect(NotificationType::count())->toBe(38);
});
