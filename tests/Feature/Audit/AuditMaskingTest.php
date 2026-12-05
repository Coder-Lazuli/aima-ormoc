<?php

use App\Enums\AccountRole;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\Profile;
use App\Models\UnmaskRequest;
use App\Models\User;
use App\Support\AuditMasking;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Support\Carbon;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
});
function maskingAdmin(string $firstName, string $lastName): User
{
    $profile = Profile::factory()->create([
        'first_name' => $firstName,
        'last_name' => $lastName,
    ]);

    // Unmasking is an app-admin capability, so this actor really is one.
    $user = User::factory()->withAppAdmin()->create([
        'password' => bcrypt('password'),
        'profile_id' => $profile->id,
    ]);

    return $user;
}

function makeAudit(?User $actor, string $subjectType, int $subjectId, string $code = 'CONTACT_CLAIMED'): Audit
{
    return Audit::create([
        'actor_id' => $actor?->id,
        'actor_role' => $actor !== null ? AccountRole::AppAdministrator : null,
        'subject_type' => $subjectType,
        'subject_id' => $subjectId,
        'action_id' => AuditActionType::where('code', $code)->first()->id,
        'description' => 'Personal detail embedded here',
        'details' => ['contact' => '0917 123 4567'],
    ]);
}

it('masks personal-info rows for a viewer who is neither subject nor actor', function (): void {
    $viewer = maskingAdmin('Admin', 'One');
    $other = maskingAdmin('Jane', 'Doe');
    $audit = makeAudit(null, 'users', $other->id)->load('action');

    expect(AuditMasking::shouldMask($audit, $viewer))->toBeTrue();
});

it('leaves the subject own records unmasked', function (): void {
    $viewer = maskingAdmin('Admin', 'One');
    $audit = makeAudit(null, 'users', $viewer->id)->load('action');

    expect(AuditMasking::shouldMask($audit, $viewer))->toBeFalse();
});

it('treats a profile row belonging to the viewer as their own record', function (): void {
    $viewer = maskingAdmin('Admin', 'One');
    $audit = makeAudit(null, 'profiles', $viewer->profile_id)->load('action');

    expect(AuditMasking::shouldMask($audit, $viewer))->toBeFalse();
});

it('does not exempt the acting admin from masking', function (): void {
    $viewer = maskingAdmin('Admin', 'One');
    $other = maskingAdmin('Jane', 'Doe');
    $audit = makeAudit($viewer, 'users', $other->id)->load('action');

    expect(AuditMasking::shouldMask($audit, $viewer))->toBeTrue();
});

it('keeps rows without personal information unmasked', function (): void {
    $viewer = maskingAdmin('Admin', 'One');
    $other = maskingAdmin('Jane', 'Doe');
    $audit = makeAudit(null, 'blood_service_facilities', 1, 'FACILITY_UPDATED')->load('action');

    expect(AuditActionType::where('code', 'FACILITY_UPDATED')->first()->contains_personal_info)->toBeFalse()
        ->and(AuditMasking::shouldMask($audit, $viewer))->toBeFalse();
});

it('unmasks a row while an active 15-minute request exists for the viewer', function (): void {
    $viewer = maskingAdmin('Admin', 'One');
    $other = maskingAdmin('Jane', 'Doe');
    $audit = makeAudit(null, 'users', $other->id)->load('action');

    UnmaskRequest::create([
        'audit_id' => $audit->id,
        'requested_by' => $viewer->appAdminAccount->id,
        'justification' => 'Case review',
        'requested_at' => now(),
        'expires_at' => now()->addMinutes(15),
    ]);

    expect(AuditMasking::shouldMask($audit, $viewer))->toBeFalse();
});

it('keeps the row masked once the request window has expired', function (): void {
    $viewer = maskingAdmin('Admin', 'One');
    $other = maskingAdmin('Jane', 'Doe');
    $audit = makeAudit(null, 'users', $other->id)->load('action');

    UnmaskRequest::create([
        'audit_id' => $audit->id,
        'requested_by' => $viewer->appAdminAccount->id,
        'justification' => 'Case review',
        'requested_at' => Carbon::now()->subMinutes(30),
        'expires_at' => Carbon::now()->subMinutes(15),
    ]);

    expect(AuditMasking::shouldMask($audit, $viewer))->toBeTrue();
});

it('replaces the description with a masked placeholder', function (): void {
    $viewer = maskingAdmin('Admin', 'One');
    $other = maskingAdmin('Jane', 'Doe');
    $audit = makeAudit(null, 'users', $other->id)->load('action');

    expect(AuditMasking::descriptionFor($audit, $viewer))->toBe(AuditMasking::PLACEHOLDER)
        ->and(AuditMasking::descriptionFor($audit, $other))->toBe('Personal detail embedded here');
});
