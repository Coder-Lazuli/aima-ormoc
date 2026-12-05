<?php

use App\Enums\AccountRole;
use App\Enums\BsfStatus;
use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Resources\Audit\AuditTable;
use App\Filament\Resources\Audit\Pages\ListAudits;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\Pages\ListBsfDecommissioned;
use App\Filament\Resources\BloodServiceFacilities\Unverified\Pages\EditUnverifiedFacility;
use App\Filament\Resources\BloodServiceFacilities\Unverified\Pages\ListUnverifiedFacilities;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ViewBsfVerified;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\Profile;
use App\Models\User;
use App\Support\AuditMasking;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| B86 / R7.2 - an app administrator opens a person's audit trail from their page: the Audit log narrowed to what the
| person did and what was done about their account or profile, which is what the person is entitled to see about
| themselves. It only narrows, so the masking of R7.3 is untouched.
*/

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $this->actingAs(User::factory()->withAppAdmin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function trailPerson(string $firstName, string $lastName): User
{
    return User::factory()->create(['profile_id' => Profile::factory()->create(['first_name' => $firstName, 'last_name' => $lastName])->id]);
}

function trailAudit(string $code, ?User $actor, string $subjectType, int $subjectId): Audit
{
    return Audit::create([
        'actor_id' => $actor?->id,
        'actor_role' => AccountRole::AppAdministrator,
        'subject_type' => $subjectType,
        'subject_id' => $subjectId,
        'action_id' => AuditActionType::where('code', $code)->firstOrFail()->id,
    ]);
}

it('offers an app administrator the audit trail of a person on their page (B86)', function (): void {
    $person = trailPerson('Jane', 'Doe');

    Livewire::test(ViewAccount::class, ['record' => $person->profile_id])
        ->assertActionVisible('auditTrail')
        ->assertActionHasUrl('auditTrail', AuditResource::getUrl('index', ['filters' => ['person' => ['user' => $person->id]]]));
});

it('shows exactly the rows the person is entitled to see about themselves (R7.2)', function (): void {
    $person = trailPerson('Jane', 'Doe');
    $other = trailPerson('John', 'Roe');

    $done = trailAudit('PROFILE_UPDATED', $person, 'users', $other->id);
    $aboutAccount = trailAudit('PROFILE_BLOCKED', $other, 'users', $person->id);
    $aboutProfile = trailAudit('PROFILE_UPDATED', $other, 'profiles', $person->profile_id);
    $unrelated = trailAudit('PROFILE_UPDATED', $other, 'users', $other->id);

    Livewire::test(ListAudits::class)
        ->filterTable('person', ['user' => $person->id])
        ->assertCanSeeTableRecords(Audit::visibleTo($person)->get())
        ->assertCanSeeTableRecords([$done, $aboutAccount, $aboutProfile])
        ->assertCanNotSeeTableRecords([$unrelated]);
});

it('keeps a masked entry masked through the person filter (R7.3)', function (): void {
    $person = trailPerson('Jane', 'Doe');
    $masked = trailAudit('PROFILE_BLOCKED', null, 'users', $person->id);

    Livewire::test(ListAudits::class)
        ->filterTable('person', ['user' => $person->id])
        ->assertCanSeeTableRecords([$masked])
        ->assertTableColumnHasDescription('subject', AuditMasking::PLACEHOLDER, $masked);
});

it('names no account to anyone but an app administrator, and shows them no rows (B86, R7.2)', function (): void {
    $person = trailPerson('Jane', 'Doe');
    trailAudit('PROFILE_UPDATED', $person, 'users', $person->id);

    $this->actingAs(User::factory()->create());

    T::seedReferenceData();
    $bank = T::facility('Ormoc Blood Bank');
    trailAudit('FACILITY_UPDATED', null, 'blood_service_facilities', $bank->bsf_id);

    expect(AuditTable::person($person->id))->toBeNull()
        ->and(AuditTable::facility($bank->bsf_id))->toBeNull();

    Livewire::test(ListAudits::class)
        ->filterTable('person', ['user' => $person->id])
        ->assertCountTableRecords(0)
        ->filterTable('facility', ['bsf' => $bank->bsf_id])
        ->assertCountTableRecords(0);
});

it('shows nothing for a person who does not exist, instead of every row (B86)', function (): void {
    trailAudit('PROFILE_UPDATED', null, 'users', trailPerson('Jane', 'Doe')->id);

    Livewire::test(ListAudits::class)
        ->filterTable('person', ['user' => 999999])
        ->assertCountTableRecords(0);
});

/*
| B87 / R7.2 - the same for a facility: the rows about it under any of its records, and not what its staff did.
*/

it('shows the rows about a facility under any of its records, and not its staff or other facilities (B87, R7.2)', function (): void {
    T::seedReferenceData();
    $bank = T::facility('Ormoc Blood Bank');
    $other = T::facility('Other Bank');
    $outside = T::unverifiedFacility('Outreach Station');
    $staff = trailPerson('Staff', 'Member');

    $itself = trailAudit('FACILITY_UPDATED', null, 'blood_service_facilities', $bank->bsf_id);
    $verifiedRecord = trailAudit('FACILITY_SUSPENDED', null, 'bsf_verified', $bank->getKey());
    $placeholder = trailAudit('FACILITY_CREATED', null, 'blood_service_facilities', $outside->bsf_id);
    $placeholderRecord = trailAudit('FACILITY_CREATED', null, 'bsf_unverified', $outside->getKey());
    $byStaff = trailAudit('PROFILE_UPDATED', $staff, 'users', $staff->id);
    $elsewhere = trailAudit('FACILITY_UPDATED', null, 'blood_service_facilities', $other->bsf_id);

    Livewire::test(ListAudits::class)
        ->filterTable('facility', ['bsf' => $bank->bsf_id])
        ->assertCanSeeTableRecords([$itself, $verifiedRecord])
        ->assertCanNotSeeTableRecords([$placeholder, $placeholderRecord, $byStaff, $elsewhere])
        ->filterTable('facility', ['bsf' => $outside->bsf_id])
        ->assertCanSeeTableRecords([$placeholder, $placeholderRecord])
        ->assertCanNotSeeTableRecords([$itself, $verifiedRecord, $byStaff, $elsewhere]);
});

it('offers an app administrator the audit trail on a verified, decommissioned and unverified facility (B87)', function (): void {
    T::seedReferenceData();
    $bank = T::facility('Ormoc Blood Bank');
    $closed = T::facility('Closed Bank');
    $closed->update(['status' => BsfStatus::Decommissioned]);
    $outside = T::unverifiedFacility('Outreach Station');

    Livewire::test(ViewBsfVerified::class, ['record' => $bank->getRouteKey()])->assertActionVisible('auditTrail');
    Livewire::test(ListBsfDecommissioned::class)->assertTableActionVisible('auditTrail', $closed);
    Livewire::test(ListUnverifiedFacilities::class)->assertTableActionVisible('auditTrail', $outside);
    Livewire::test(ListAudits::class)->filterTable('facility', ['bsf' => $closed->bsf_id])->assertActionVisible('backToSubject');
    Livewire::test(EditUnverifiedFacility::class, ['record' => $outside->getKey()])
        ->assertActionHasUrl('auditTrail', AuditResource::getUrl('index', ['filters' => ['facility' => ['bsf' => $outside->bsf_id]]]));
});
