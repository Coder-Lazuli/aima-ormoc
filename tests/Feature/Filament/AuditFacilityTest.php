<?php

use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\Pages\ListBsfDecommissioned;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\EditBsfVerified;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\ViewBsfVerified;
use App\Jobs\DecommissionFacilityJob;
use App\Jobs\DeliverNotificationContact;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});
function makeVerifiedFacility(string $displayName = 'Ormoc Blood Bank'): BsfVerified
{
    $verified = BsfVerified::factory()->create([
        'kind' => BsfKind::BloodBank->value,
        'status' => BsfStatus::Active->value,
        'display_name' => $displayName,
    ]);

    return $verified->fresh();
}

function makeAuditedFacilityStaff(
    BsfVerified $facility,
    BsfStaffRole $role,
    bool $suspended = false,
    ?BsfKind $kind = null,
): BsfStaffAccount {
    if ($kind !== null) {
        $facility->update(['kind' => $kind]);
    }

    return BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED'])->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role->value,
        'suspended' => $suspended,
    ]);
}

it('records FACILITY_CREATED when a verified facility is created', function (): void {
    $method = new ReflectionMethod(CreateBsfVerified::class, 'handleRecordCreation');
    $verified = $method->invoke(new CreateBsfVerified, [
        'full_name' => 'Ormoc City Blood Bank',
        'display_name' => 'Ormoc City Blood Bank',
        'kind' => BsfKind::BloodBank->value,
        'logo_img' => 'bsf/logos/ormoc-city-blood-bank.png',
    ]);

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_CREATED'))->firstOrFail();

    expect($verified)->toBeInstanceOf(BsfVerified::class)
        ->and($audit->subject_type)->toBe('blood_service_facilities')
        ->and($audit->subject_id)->toBe($verified->bsf_id)
        ->and($audit->details)->toBe(['verified' => true])
        ->and(Notification::query()->count())->toBe(0);
});

it('records FACILITY_UPDATED with only the changed fields when a verified facility is edited', function (): void {
    $verified = makeVerifiedFacility();

    $method = new ReflectionMethod(EditBsfVerified::class, 'handleRecordUpdate');
    $method->invoke(new EditBsfVerified, $verified, [
        'full_name' => 'Ormoc Regional Blood Bank',
        'display_name' => 'Ormoc Regional Blood Bank',
        'kind' => BsfKind::BloodStation->value,
    ]);

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_UPDATED'))->firstOrFail();

    expect($audit->subject_id)->toBe($verified->bsf_id)
        ->and(array_keys($audit->details['changes']))->toEqualCanonicalizing(['full_name', 'display_name', 'kind'])
        ->and($audit->details['changes']['kind'])->toBe(['BLOOD_BANK', 'BLOOD_STATION'])
        ->and(Notification::query()->count())->toBe(0);
});

it('does not record FACILITY_UPDATED when an edit changes nothing', function (): void {
    $verified = makeVerifiedFacility();

    $method = new ReflectionMethod(EditBsfVerified::class, 'handleRecordUpdate');
    $method->invoke(new EditBsfVerified, $verified, [
        'full_name' => 'Ormoc Blood Bank',
        'display_name' => 'Ormoc Blood Bank',
        'kind' => BsfKind::BloodBank->value,
    ]);

    expect(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_UPDATED'))->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('notifies only same-facility administrators including suspended administrators when a facility is suspended', function (): void {
    $verified = makeVerifiedFacility();
    $otherFacility = makeVerifiedFacility('Other Blood Bank');
    $activeAdmin = makeAuditedFacilityStaff($verified, BsfStaffRole::Administrator);
    $suspendedAdmin = makeAuditedFacilityStaff($verified, BsfStaffRole::Administrator, suspended: true);
    makeAuditedFacilityStaff($verified, BsfStaffRole::Staff);
    makeAuditedFacilityStaff($otherFacility, BsfStaffRole::Administrator);

    Livewire::test(ViewBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->callAction('suspend');

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_SUSPENDED'))->firstOrFail();
    $notification = Notification::query()->firstOrFail();
    $audience = NotificationAudience::query()->orderBy('user_id')->get();

    expect($verified->fresh()->status)->toBe(BsfStatus::Suspended)
        ->and($audit->subject_id)->toBe($verified->bsf_id)
        ->and($notification->type()->value('code'))->toBe('FACILITY_SUSPENDED')
        ->and($notification->notification)->toEqualCanonicalizing([
            'facility_id' => $verified->bsf_id,
            'from_status' => BsfStatus::Active->value,
            'to_status' => BsfStatus::Suspended->value,
        ])
        ->and($audience->pluck('user_id')->all())->toEqualCanonicalizing([
            $activeAdmin->user_id,
            $suspendedAdmin->user_id,
        ])
        ->and($audience->pluck('role')->unique()->all())->toBe([AccountRole::BloodBankAdministrator]);
    Queue::assertPushedTimes(DeliverNotificationContact::class, 2);
    Queue::assertPushed(
        DeliverNotificationContact::class,
        fn (DeliverNotificationContact $job): bool => $job->notificationId === $notification->id
            && $job->afterCommit,
    );
});

it('maps a blood station administrator audience to its concrete role', function (): void {
    $verified = makeVerifiedFacility('Ormoc Blood Station');
    $admin = makeAuditedFacilityStaff($verified, BsfStaffRole::Administrator, kind: BsfKind::BloodStation);

    Livewire::test(ViewBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->callAction('suspend');

    expect(NotificationAudience::query()->sole()->user_id)->toBe($admin->user_id)
        ->and(NotificationAudience::query()->sole()->role)->toBe(AccountRole::BloodStationAdministrator);
});

it('notifies when an admin reactivates a suspended facility from the table', function (): void {
    $verified = makeVerifiedFacility();
    $verified->update(['status' => BsfStatus::Suspended]);
    $admin = makeAuditedFacilityStaff($verified, BsfStaffRole::Administrator);

    Livewire::test(ViewBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->callAction('reactivate');

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_REACTIVATED'))->firstOrFail();
    $notification = Notification::query()->firstOrFail();
    $audience = NotificationAudience::query()->sole();

    expect($verified->fresh()->status)->toBe(BsfStatus::Active)
        ->and($audit->subject_id)->toBe($verified->bsf_id)
        ->and($audit->details)->toBe(['from_status' => BsfStatus::Suspended->value])
        ->and($notification->type()->value('code'))->toBe('FACILITY_REACTIVATED')
        ->and($notification->notification)->toEqualCanonicalizing([
            'facility_id' => $verified->bsf_id,
            'from_status' => BsfStatus::Suspended->value,
            'to_status' => BsfStatus::Active->value,
        ])
        ->and($audience->user_id)->toBe($admin->user_id)
        ->and($audience->role)->toBe(AccountRole::BloodBankAdministrator);
});

it('says what is in flight in the Suspend and Decommission confirmations (R3.1)', function (): void {
    $verified = makeVerifiedFacility();

    foreach (['suspend', 'decommission'] as $action) {
        $page = Livewire::test(ViewBsfVerified::class, ['record' => $verified->getRouteKey()])->mountAction($action);

        expect((string) $page->instance()->getMountedAction()->getModalDescription())
            ->toContain('Nothing is in flight for this facility.');
    }
});

it('notifies when an admin decommissions a facility from the table, and queues the rest', function (): void {
    Queue::fake([DecommissionFacilityJob::class]);
    $verified = makeVerifiedFacility();
    $admin = makeAuditedFacilityStaff($verified, BsfStaffRole::Administrator);

    Livewire::test(ViewBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->callAction('decommission', ['facility_name' => $verified->display_name])
        ->assertHasNoActionErrors();

    Queue::assertPushed(DecommissionFacilityJob::class, 1);

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_DECOMMISSIONED'))->firstOrFail();
    $notification = Notification::query()->firstOrFail();

    expect($verified->fresh()->status)->toBe(BsfStatus::Decommissioned)
        ->and($audit->subject_id)->toBe($verified->bsf_id)
        ->and($notification->type()->value('code'))->toBe('FACILITY_DECOMMISSIONED')
        ->and($notification->notification)->toEqualCanonicalizing([
            'facility_id' => $verified->bsf_id,
            'from_status' => BsfStatus::Active->value,
            'to_status' => BsfStatus::Decommissioned->value,
        ])
        ->and(NotificationAudience::query()->sole()->user_id)->toBe($admin->user_id);
});

it('notifies when an admin reinstates a facility from the decommissioned table', function (): void {
    $verified = makeVerifiedFacility();
    $verified->update(['status' => BsfStatus::Decommissioned]);
    $admin = makeAuditedFacilityStaff($verified, BsfStaffRole::Administrator);

    Livewire::test(ListBsfDecommissioned::class)
        ->callTableAction('reinstate', $verified->id);

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_REACTIVATED'))->firstOrFail();
    $notification = Notification::query()->firstOrFail();

    expect($verified->fresh()->status)->toBe(BsfStatus::Active)
        ->and($audit->subject_id)->toBe($verified->bsf_id)
        ->and($audit->details)->toBe(['from_status' => BsfStatus::Decommissioned->value])
        ->and($notification->type()->value('code'))->toBe('FACILITY_REACTIVATED')
        ->and($notification->notification)->toEqualCanonicalizing([
            'facility_id' => $verified->bsf_id,
            'from_status' => BsfStatus::Decommissioned->value,
            'to_status' => BsfStatus::Active->value,
        ])
        ->and(NotificationAudience::query()->sole()->user_id)->toBe($admin->user_id);
});

it('rejects update when base version is stale', function (): void {
    $verified = makeVerifiedFacility();
    $verified->bsf->update(['version' => 2]);

    $method = new ReflectionMethod(EditBsfVerified::class, 'handleRecordUpdate');
    $method->invoke(new EditBsfVerified, $verified, [
        'full_name' => 'New Name',
        'display_name' => $verified->display_name,
        'kind' => $verified->kind->value,
        'base_version' => 1,
        'verified_version' => $verified->version,
    ]);
})->throws(ValidationException::class, 'This record was modified by another user');

it('rejects update when verified version is stale', function (): void {
    $verified = makeVerifiedFacility();
    $verified->update(['version' => 2]);

    $method = new ReflectionMethod(EditBsfVerified::class, 'handleRecordUpdate');
    $method->invoke(new EditBsfVerified, $verified, [
        'full_name' => $verified->bsf->full_name,
        'display_name' => 'New Display',
        'kind' => $verified->kind->value,
        'base_version' => $verified->bsf->version,
        'verified_version' => 1,
    ]);
})->throws(ValidationException::class, 'This record was modified by another user');

it('increments both version counters on successful update', function (): void {
    $verified = makeVerifiedFacility();

    expect($verified->version)->toBe(1)
        ->and($verified->bsf->version)->toBe(1);

    $method = new ReflectionMethod(EditBsfVerified::class, 'handleRecordUpdate');
    $method->invoke(new EditBsfVerified, $verified, [
        'full_name' => 'Updated Name',
        'display_name' => $verified->display_name,
        'kind' => $verified->kind->value,
        'base_version' => 1,
        'verified_version' => 1,
    ]);

    expect($verified->fresh()->version)->toBe(2)
        ->and($verified->bsf->fresh()->version)->toBe(2);
});

it('increments version counters on status change from table action', function (): void {
    $verified = makeVerifiedFacility();

    Livewire::test(ViewBsfVerified::class, ['record' => $verified->getRouteKey()])
        ->callAction('suspend');

    expect($verified->fresh()->version)->toBe(2)
        ->and($verified->bsf->fresh()->version)->toBe(2);
});
