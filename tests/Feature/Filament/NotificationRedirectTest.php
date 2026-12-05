<?php

use App\Enums\AccountRole;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Enums\NotificationCategory;
use App\Filament\Facility\Pages\Notifications as FacilityNotifications;
use App\Filament\Facility\Pages\Tenancy\EditFacilityProfile;
use App\Filament\Facility\Resources\BloodDrives\BloodDriveResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Resources\OutboundBatches\OutboundBatchResource;
use App\Filament\Notifications\CustomDatabaseNotifications;
use App\Filament\Pages\Notifications as AdminNotifications;
use App\Filament\Resources\Audit\AuditResource;
use App\Filament\Resources\BloodServiceFacilities\Decommissioned\BsfDecommissionedResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\AuditActionType;
use App\Models\BloodDrive;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\NotificationType;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R6.1 (B169, drafted) — clicking a notification marks it read and goes to what it is about, on each panel. The link is worked out at
| the click with the viewer's own access, so what is no longer theirs leads nowhere; a kind that leads nowhere is only marked read.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});

/** A notification of a seeded kind in the user's bell. */
function redirectNotice(User $user, string $code, array $payload = [], AccountRole $role = AccountRole::All): NotificationAudience
{
    $notification = Notification::create([
        'type' => NotificationType::where('code', $code)->sole()->id,
        'notification' => $payload,
        'created_at' => now(),
    ]);

    return NotificationAudience::create([
        'user_id' => $user->id,
        'notification_id' => $notification->id,
        'role' => $role,
        'read' => false,
    ]);
}

function redirectAsFacility(object $test): void
{
    $test->bank = T::facility('Ormoc Blood Bank');
    $test->staff = T::staff(T::user(T::profile('Clerk', 'Sender')), $test->bank, 'ADMINISTRATOR');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $test->actingAs($test->staff->user, 'facility');
    Filament::setTenant($test->bank);
}

function redirectAsAdmin(object $test): User
{
    $user = T::user(T::profile('Head', 'Admin'));
    $id = (string) Str::uuid();
    AppAdminAccount::create(['id' => $id, 'user_id' => $user->id, 'created_by' => $id, 'updated_by' => $id]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $test->actingAs($user);

    return $user;
}

it('marks a facility notice read and opens the blood drive it is about, and says so when the drive is no longer the facility\'s (R6.1, R7.4)', function (): void {
    redirectAsFacility($this);
    $drive = BloodDrive::factory()->create(['headed_by_verified_bsf' => $this->bank->id, 'venue_name' => 'Cogon Plaza Drive', 'created_by' => $this->staff->id]);
    $theirs = BloodDrive::factory()->create(['headed_by_verified_bsf' => T::facility('Maasin Blood Bank')->id, 'venue_name' => 'Maasin Drive']);

    $notice = redirectNotice($this->staff->user, 'DRIVE_PARTNER_INVITED', ['blood_drive_id' => $drive->getKey()]);
    $stray = redirectNotice($this->staff->user, 'DRIVE_PARTNER_INVITED', ['blood_drive_id' => $theirs->getKey()]);

    Livewire::test(CustomDatabaseNotifications::class)
        ->call('openNotification', (string) $notice->id)
        ->assertRedirect(BloodDriveResource::getUrl('view', ['record' => $drive]))
        ->call('openNotification', (string) $stray->id)
        ->assertNoRedirect()
        ->assertNotified('This is no longer available.');

    expect($notice->fresh()->read)->toBeTrue()
        ->and($stray->fresh()->read)->toBeTrue();
});

it('opens the page of a unit the facility holds, and nothing for one it never had (R6.1, R7.4)', function (): void {
    redirectAsFacility($this);
    $held = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $foreign = T::unit(T::facility('Maasin Blood Bank'), T::staff(T::user(T::profile('Clerk', 'Other')), T::facility('Baybay Blood Bank')), BloodUnitStatus::Stored);

    $mine = redirectNotice($this->staff->user, 'INCOMING_UNIT_RESERVED', ['blood_unit_ids' => [(string) $foreign->getKey(), (string) $held->getKey()]]);
    $notMine = redirectNotice($this->staff->user, 'INCOMING_UNIT_WITHDRAWN', ['blood_unit_id' => (string) $foreign->getKey()]);

    Livewire::test(CustomDatabaseNotifications::class)
        ->call('openNotification', (string) $mine->id)
        ->assertRedirect(BloodUnitResource::getUrl('view', ['record' => $held]))
        ->call('openNotification', (string) $notMine->id)
        ->assertNoRedirect()
        ->assertNotified('This is no longer available.');
});

it('opens the facility profile and the account page for the notices about them (R6.1)', function (string $code, string $where): void {
    redirectAsFacility($this);
    $notice = redirectNotice($this->staff->user, $code);

    Livewire::test(CustomDatabaseNotifications::class)
        ->call('openNotification', (string) $notice->id)
        ->assertRedirect($where === 'profile' ? EditFacilityProfile::getUrl() : Filament::getProfileUrl());

    expect($notice->fresh()->read)->toBeTrue();
})->with([
    'kind changed' => ['FACILITY_KIND_CHANGED', 'profile'],
    'suspended' => ['FACILITY_SUSPENDED', 'profile'],
    'contact revoked' => ['FACILITY_CONTACT_REVOKED', 'profile'],
    'staff role changed' => ['BSF_STAFF_ROLE_CHANGED', 'account'],
    'password changed' => ['PASSWORD_CHANGED', 'account'],
    'device trusted' => ['DEVICE_TRUSTED', 'account'],
]);

it('opens the audit record, a facility\'s own page, and the account page for an app administrator (R6.1, R3.7)', function (): void {
    $admin = redirectAsAdmin($this);
    $audit = Audit::create([
        'actor_id' => $admin->id,
        'actor_role' => AccountRole::AppAdministrator,
        'subject_type' => 'users',
        'subject_id' => $admin->id,
        'action_id' => AuditActionType::query()->firstOrFail()->id,
        'description' => 'A record',
        'details' => [],
    ]);
    $active = T::facility('Maasin Blood Bank');
    $gone = T::facility('Baybay Blood Bank');
    $gone->update(['status' => BsfStatus::Decommissioned->value]);

    $unmask = redirectNotice($admin, 'UNMASK_REQUESTED', ['audit_id' => $audit->id]);
    $finished = redirectNotice($admin, 'FACILITY_DECOMMISSION_FINISHED', ['facility_id' => $gone->bsf_id]);
    $stopped = redirectNotice($admin, 'FACILITY_DECOMMISSION_STOPPED', ['facility_id' => $active->bsf_id]);
    $security = redirectNotice($admin, 'PASSWORD_CHANGED');

    Livewire::test(CustomDatabaseNotifications::class)
        ->call('openNotification', (string) $unmask->id)->assertRedirect(AuditResource::getUrl('view', ['record' => $audit]))
        ->call('openNotification', (string) $finished->id)->assertRedirect(BsfDecommissionedResource::getUrl('view', ['record' => $gone->fresh()]))
        ->call('openNotification', (string) $stopped->id)->assertRedirect(BsfVerifiedResource::getUrl('view', ['record' => $active]))
        ->call('openNotification', (string) $security->id)->assertRedirect(Filament::getProfileUrl());
});

it('only marks read a notice of a kind that leads nowhere, and finds no one else\'s notice (R6.1)', function (): void {
    $admin = redirectAsAdmin($this);
    $type = NotificationType::create(['code' => 'NO_WHERE_TEST', 'category' => NotificationCategory::Operational, 'description' => 'Leads nowhere', 'active' => true]);
    $notification = Notification::create(['type' => $type->id, 'notification' => [], 'created_at' => now()]);
    $notice = NotificationAudience::create(['user_id' => $admin->id, 'notification_id' => $notification->id, 'role' => AccountRole::All, 'read' => false]);
    $someoneElses = redirectNotice(T::user(T::profile('Other', 'Person')), 'PASSWORD_CHANGED');

    Livewire::test(CustomDatabaseNotifications::class)
        ->call('openNotification', (string) $notice->id)
        ->assertNoRedirect()
        ->assertNotNotified();

    expect($notice->fresh()->read)->toBeTrue();
    Livewire::test(CustomDatabaseNotifications::class)->call('openNotification', (string) $someoneElses->id)->assertNotFound();

    expect($someoneElses->fresh()->read)->toBeFalse();
});

it('opens a row of the Notifications page the same way, marking it read (R6.1)', function (): void {
    $admin = redirectAsAdmin($this);
    $notice = redirectNotice($admin, 'PASSWORD_CHANGED');

    Livewire::test(AdminNotifications::class)
        ->callTableAction('open', $notice)
        ->assertRedirect(Filament::getProfileUrl());

    expect($notice->fresh()->read)->toBeTrue();
});

it('opens the batch a unit notice names, on the side the facility is on, and says so for a facility that is on neither (R6.1, R7.4)', function (): void {
    redirectAsFacility($this);
    $peer = T::facility('Maasin Blood Bank');
    $peerStaff = T::staff(T::user(T::profile('Clerk', 'Receiver')), $peer, 'ADMINISTRATOR');
    $third = T::facility('Baybay Blood Bank');
    $thirdStaff = T::staff(T::user(T::profile('Clerk', 'Third')), $third, 'ADMINISTRATOR');
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $batch = T::putInBatch($unit, $peer->bsf_id, $this->staff);

    // The sender is told its units were turned down; the receiver, that the sender can no longer supply them.
    $turnedDown = redirectNotice($this->staff->user, 'INCOMING_UNIT_REJECTED', ['blood_batch_id' => $batch->getKey(), 'blood_unit_ids' => [(string) $unit->getKey()]]);
    $withdrawn = redirectNotice($peerStaff->user, 'INCOMING_UNIT_WITHDRAWN', ['blood_batch_id' => $batch->getKey(), 'blood_unit_ids' => [(string) $unit->getKey()]]);
    $stray = redirectNotice($thirdStaff->user, 'INCOMING_UNIT_WITHDRAWN', ['blood_batch_id' => $batch->getKey(), 'blood_unit_ids' => [(string) $unit->getKey()]]);

    Livewire::test(CustomDatabaseNotifications::class)
        ->call('openNotification', (string) $turnedDown->id)
        ->assertRedirect(OutboundBatchResource::getUrl('view', ['record' => $batch]));

    redirectSwitchTo($peerStaff, $peer);
    Livewire::test(CustomDatabaseNotifications::class)
        ->call('openNotification', (string) $withdrawn->id)
        ->assertRedirect(InboundBatchResource::getUrl('view', ['record' => $batch]));

    redirectSwitchTo($thirdStaff, $third);
    Livewire::test(CustomDatabaseNotifications::class)
        ->call('openNotification', (string) $stray->id)
        ->assertNoRedirect()
        ->assertNotified('This is no longer available.');
});

function redirectSwitchTo(object $staff, object $facility): void
{
    test()->actingAs($staff->user, 'facility');
    Filament::setTenant($facility);
}

it('keeps each panel to the notices of its own role for someone who is both facility staff and an app administrator (R6.1)', function (): void {
    redirectAsFacility($this);
    $user = $this->staff->user;
    $id = (string) Str::uuid();
    AppAdminAccount::create(['id' => $id, 'user_id' => $user->id, 'created_by' => $id, 'updated_by' => $id]);

    $drive = redirectNotice($user, 'DRIVE_PARTNER_INVITED', ['blood_drive_id' => 1], AccountRole::BloodBankAdministrator);
    $unmask = redirectNotice($user, 'UNMASK_REQUESTED', ['audit_id' => 1], AccountRole::AppAdministrator);
    $security = redirectNotice($user, 'PASSWORD_CHANGED');

    $listed = function (string $panel) use ($user): array {
        Filament::setCurrentPanel(Filament::getPanel($panel));
        test()->actingAs($user, $panel === 'facility' ? 'facility' : 'web');

        return Livewire::test(CustomDatabaseNotifications::class)->instance()->getNotifications()->pluck('id')->sort()->values()->all();
    };

    expect($listed('facility'))->toBe(collect([$drive->id, $security->id])->sort()->values()->all())
        ->and($listed('admin'))->toBe(collect([$unmask->id, $security->id])->sort()->values()->all());

    // The administrator panel cannot open a facility notice, however it is asked for.
    Livewire::test(CustomDatabaseNotifications::class)->call('openNotification', (string) $drive->id)->assertNotFound();
    expect($drive->fresh()->read)->toBeFalse();
});

it('still draws the bell and opens a notice on a page outside any facility, such as the account settings (R6.1)', function (): void {
    redirectAsFacility($this);
    $notice = redirectNotice($this->staff->user, 'PASSWORD_CHANGED');
    Filament::setTenant(null);

    $bell = Livewire::test(CustomDatabaseNotifications::class);

    // The See all link is made for the person's own facility, and the notice opens.
    expect($bell->instance()->getAllNotificationsUrl())->toBe(FacilityNotifications::getUrl(tenant: $this->bank));

    Filament::setTenant(null);
    $bell->call('openNotification', (string) $notice->id)->assertRedirect(Filament::getProfileUrl());
});
