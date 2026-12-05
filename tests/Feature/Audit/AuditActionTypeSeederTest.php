<?php

use App\Enums\AuditCategory;
use App\Models\AuditActionType;
use Database\Seeders\AuditActionTypeSeeder;

it('seeds every audit action type listed in Appendix B plus the facility additions', function (): void {
    (new AuditActionTypeSeeder)->run();

    // Appendix B's 48 are the floor; codes added since are seeded too, so the count is not pinned.
    expect(AuditActionType::count())->toBeGreaterThanOrEqual(48)
        ->and(AuditActionType::where('code', 'FACILITY_CREATED')->value('contains_personal_info'))->toBeFalse()
        ->and(AuditActionType::where('code', 'DEVICE_REVOKED')->value('category'))->toBe(AuditCategory::Security)
        ->and(AuditActionType::where('code', 'FACILITY_REACTIVATED')->exists())->toBeTrue()
        ->and(AuditActionType::where('code', 'BSF_STAFF_ACCOUNT_REACTIVATED')->exists())->toBeTrue()
        ->and(AuditActionType::where('code', 'APP_ADMIN_ACCOUNT_SUSPENDED')->exists())->toBeTrue()
        ->and(AuditActionType::where('code', 'TERMS_ACCEPTED')->value('category'))->toBe(AuditCategory::Privacy)
        ->and(AuditActionType::where('code', 'AUDIT_UNMASKED')->value('category'))->toBe(AuditCategory::Security)
        ->and(AuditActionType::where('code', 'AUDIT_UNMASKED')->value('contains_personal_info'))->toBeTrue()
        ->and(AuditActionType::where('code', 'ADMIN_ACCOUNT_SUSPENDED')->exists())->toBeFalse();
});

it('does not duplicate codes when the seeder runs again', function (): void {
    (new AuditActionTypeSeeder)->run();
    $once = AuditActionType::count();
    (new AuditActionTypeSeeder)->run();

    expect(AuditActionType::count())->toBe($once);
});
