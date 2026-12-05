<?php

use App\Enums\AccountRole;
use App\Enums\BsfStatus;
use App\Filament\Resources\Audit\AuditLinks;
use App\Filament\Resources\BloodServiceFacilities\Unverified\UnverifiedFacilityResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\Profile;
use App\Models\User;
use App\Support\AuditMasking;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Tests\Support\BloodUnitFixtures as T;

/*
| B83, R7.2 — an audit entry's subject and actor open their record, for an active app administrator only, and only
| where the record has a page. Masking (R7.3) hides the description and details, never the subject, so a link names
| nothing the entry does not already show.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    (new AuditActionTypeSeeder)->run();

    $this->admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'VERIFIED']);
    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function auditAbout(string $type, int|string $id, string $action = 'FACILITY_UPDATED', ?User $actor = null, array $more = []): Audit
{
    return Audit::create([
        'actor_id' => $actor?->id,
        'actor_role' => $actor === null ? null : AccountRole::AppAdministrator,
        'is_system' => $actor === null,
        'subject_type' => $type,
        'subject_id' => $id,
        'action_id' => AuditActionType::where('code', $action)->firstOrFail()->id,
        ...$more,
    ])->fresh();
}

it('opens a person\'s Persons page from the subject, whether the entry names the user or the profile (R7.2, B83)', function (): void {
    $person = User::factory()->create(['status' => 'VERIFIED']);
    $url = AccountResource::getUrl('view', ['record' => $person->profile_id]);

    expect(AuditLinks::subject(auditAbout('users', $person->id, 'PROFILE_BLOCKED'), $this->admin))->toBe($url)
        ->and(AuditLinks::subject(auditAbout('profiles', $person->profile_id, 'PROFILE_BLOCKED'), $this->admin))->toBe($url);
});

it('leaves a profile that holds no account as plain text (R7.2, B83)', function (): void {
    $profile = Profile::factory()->create();

    expect(AuditLinks::subject(auditAbout('profiles', $profile->id, 'PROFILE_BLOCKED'), $this->admin))->toBeNull();
});

it('opens a verified facility, however the entry names it, and an unverified one for editing (R7.2, B83)', function (): void {
    $verified = T::facility('Ormoc Blood Bank');
    $verifiedUrl = BsfVerifiedResource::getUrl('view', ['record' => $verified->getKey()]);
    $unverified = T::unverifiedFacility('Outreach Station');

    expect(AuditLinks::subject(auditAbout('bsf_verified', $verified->getKey()), $this->admin))->toBe($verifiedUrl)
        ->and(AuditLinks::subject(auditAbout('blood_service_facilities', $verified->bsf_id), $this->admin))->toBe($verifiedUrl)
        ->and(AuditLinks::subject(auditAbout('bsf_unverified', $unverified->getKey()), $this->admin))
        ->toBe(UnverifiedFacilityResource::getUrl('edit', ['record' => $unverified->getKey()]))
        ->and(AuditLinks::subject(auditAbout('blood_service_facilities', $unverified->bsf_id), $this->admin))
        ->toBe(UnverifiedFacilityResource::getUrl('edit', ['record' => $unverified->getKey()]));
});

it('leaves a decommissioned facility, a promoted unverified one and an unknown subject as plain text (R7.2, B83)', function (): void {
    $gone = T::facility('Closed Bank');
    $gone->update(['status' => BsfStatus::Decommissioned]);

    $promoted = T::unverifiedFacility('Promoted Station');
    $promoted->update(['promoted_to_bsf_verified_id' => T::facility('Promoted Bank')->getKey()]);

    expect(AuditLinks::subject(auditAbout('bsf_verified', $gone->getKey()), $this->admin))->toBeNull()
        ->and(AuditLinks::subject(auditAbout('bsf_unverified', $promoted->getKey()), $this->admin))->toBeNull()
        ->and(AuditLinks::subject(auditAbout('contacts', 1), $this->admin))->toBeNull()
        ->and(AuditLinks::subject(auditAbout('bsf_verified', 999999), $this->admin))->toBeNull();
});

it('opens the actor\'s Persons page, and nothing for a system entry (R7.2, B83)', function (): void {
    $person = User::factory()->create(['status' => 'VERIFIED']);

    expect(AuditLinks::actor(auditAbout('users', $person->id, 'PROFILE_BLOCKED', $this->admin), $this->admin))
        ->toBe(AccountResource::getUrl('view', ['record' => $this->admin->profile_id]))
        ->and(AuditLinks::actor(auditAbout('users', $person->id, 'PROFILE_BLOCKED'), $this->admin))->toBeNull();
});

it('gives no link to anyone but an active app administrator in the admin panel (R7.2, B83)', function (): void {
    $audit = auditAbout('bsf_verified', T::facility('Ormoc Blood Bank')->getKey());
    $plain = User::factory()->create(['status' => 'VERIFIED']);

    $suspended = User::factory()->withAppAdmin()->create(['status' => 'VERIFIED']);
    $suspended->appAdminAccount->update(['suspended' => true]);

    expect(AuditLinks::subject($audit, $plain))->toBeNull()
        ->and(AuditLinks::subject($audit, $suspended->fresh()))->toBeNull()
        ->and(AuditLinks::subject($audit, null))->toBeNull();

    // The facility panel's audit view shares the table, and has none of these pages.
    Filament::setCurrentPanel(Filament::getPanel('facility'));

    expect(AuditLinks::subject($audit, $this->admin))->toBeNull();
});

it('links a masked entry to the same page as an unmasked one and carries none of its text (R7.3, B83)', function (): void {
    $person = User::factory()->create(['status' => 'VERIFIED']);
    $masked = AuditActionType::where('contains_personal_info', true)->firstOrFail();

    $audit = auditAbout('users', $person->id, $masked->code, $this->admin, [
        'description' => 'Secret description 48151623',
        'details' => ['note' => 'Secret detail 48151623'],
    ]);
    $link = AuditLinks::subject($audit, $this->admin);

    expect(AuditMasking::shouldMask($audit, $this->admin))->toBeTrue()
        ->and($link)->toBe(AccountResource::getUrl('view', ['record' => $person->profile_id]))
        ->and($link)->not->toContain('48151623');
});
