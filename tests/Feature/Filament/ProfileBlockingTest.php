<?php

use App\Actions\BlockProfileAction;
use App\Actions\UnblockProfileAction;
use App\Enums\AccountRole;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Jobs\DeliverNotificationContact;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\Contact;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\Profile;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    // The acting user blocks profiles, which is an app-admin capability.
    $admin = User::factory()->withAppAdmin()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});
function makeProfile(string $blockStatus = 'ACTIVE', string $lastName = 'Dela Cruz'): Profile
{
    return Profile::factory()->create([
        'first_name' => 'Juan',
        'last_name' => $lastName,
        'sex' => 'MALE',
        'birthdate' => '1990-01-01',
        'block_status' => $blockStatus,
    ]);
}

function makeLinkedUser(Profile $profile): User
{
    $user = User::factory()->create([
        'profile_id' => $profile->id,
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
    ]);

    Contact::create([
        'contact' => $user->id.'_user@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'created_at' => now(),
    ]);

    return $user;
}

function makeAllAccounts(User $user, bool $suspended = false): array
{
    return [
        // This test wants a user who holds every account type at once. The
        // factory no longer promotes everyone to app admin, so mint the admin
        // account here - created_by/updated_by are self-referencing, hence the
        // row's own id. The caller destructures positionally, so the shape must
        // stay three entries.
        AppAdminAccount::firstOrCreate(
            ['user_id' => $user->id],
            ['id' => (string) Str::uuid(), 'created_by' => null, 'updated_by' => null, 'suspended' => $suspended],
        ),
        BsfStaffAccount::factory()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'role' => 'STAFF',
            'suspended' => $suspended,
            'created_at' => now(),
        ]),
        DonorAccount::factory()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'active_status' => $suspended ? 'SUSPENDED' : 'ACTIVE',
            'created_at' => now(),
        ]),
    ];
}

it('shows the name of the admin who blocked a profile', function (): void {
    Profile::factory()->create([
        'first_name' => 'App',
        'last_name' => 'Administrator',
        'sex' => 'MALE',
        'birthdate' => '1990-01-01',
        'block_status' => 'ACTIVE',
    ]);
    auth()->user()->profile_id = Profile::where('last_name', 'Administrator')->first()->id;
    auth()->user()->save();

    $profile = makeProfile(blockStatus: 'BLOCKED');
    makeLinkedUser($profile);
    $profile->update([
        'blocked_by' => auth()->user()->appAdminAccount->id,
    ]);

    Livewire::test(ViewAccount::class, ['record' => $profile->id])
        ->assertSee('Blocked by')
        ->assertSee('APP ADMINISTRATOR');
});

it('blocks a profile and cascades suspension to every linked account', function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    $profile = makeProfile();
    $user = makeLinkedUser($profile);
    [$adminAccount, $staffAccount, $donorAccount] = makeAllAccounts($user);

    Livewire::test(ViewAccount::class, ['record' => $profile->id])
        ->callAction('blockProfile')
        ->assertHasNoActionErrors()
        ->assertOk();

    $fresh = $profile->fresh();

    expect($fresh->block_status)->toBe(ProfileBlockStatus::Blocked)
        ->and($fresh->block_requested_at)->not->toBeNull()
        ->and($fresh->blocked_by)->toBe(auth()->user()->appAdminAccount->id)
        ->and($fresh->version)->toBe(2)
        ->and($adminAccount->fresh()->suspended)->toBeTrue()
        ->and($staffAccount->fresh()->suspended)->toBeTrue()
        ->and($donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Suspended)
        ->and($donorAccount->fresh()->version)->toBe(2);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'PROFILE_BLOCKED'))
        ->firstOrFail();

    $notification = Notification::query()->firstOrFail();

    expect($audit->subject_type)->toBe('profiles')
        ->and($audit->subject_id)->toBe($profile->id)
        ->and($audit->details['accounts_suspended'])->toContain('app_admin', 'bsf_staff', 'donor')
        ->and($notification->type()->firstOrFail()->code)->toBe('PROFILE_BLOCKED')
        ->and($notification->notification)->toBe([
            'profile_id' => $profile->id,
            'accounts_suspended' => ['app_admin', 'bsf_staff', 'donor'],
        ])
        ->and(NotificationAudience::count())->toBe(1)
        ->and(NotificationAudience::query()->firstOrFail()->user_id)->toBe($user->id)
        ->and(NotificationAudience::query()->firstOrFail()->role)->toBe(AccountRole::All);

    Queue::assertPushed(
        DeliverNotificationContact::class,
        fn (DeliverNotificationContact $job): bool => $job->notificationId === $notification->id
            && $job->userId === $user->id
            && $job->afterCommit,
    );
});

it('blocks a profile with no linked accounts', function (): void {
    $profile = makeProfile();
    $user = makeLinkedUser($profile);

    app(BlockProfileAction::class)->handle($profile);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'PROFILE_BLOCKED'))
        ->firstOrFail();
    $notification = Notification::query()->firstOrFail();

    expect($audit->details['accounts_suspended'])->toBe([])
        ->and($notification->type()->firstOrFail()->code)->toBe('PROFILE_BLOCKED')
        ->and($notification->notification)->toBe([
            'profile_id' => $profile->id,
            'accounts_suspended' => [],
        ])
        ->and(NotificationAudience::count())->toBe(1)
        ->and(NotificationAudience::query()->firstOrFail()->user_id)->toBe($user->id)
        ->and(NotificationAudience::query()->firstOrFail()->role)->toBe(AccountRole::All);
});

it('hides the block action on an already-blocked profile', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');
    makeLinkedUser($profile);

    Livewire::test(ViewAccount::class, ['record' => $profile->id])
        ->assertActionHidden('blockProfile');
});

it('rejects blocking an already-blocked profile', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');

    expect(fn () => app(BlockProfileAction::class)->handle($profile))
        ->toThrow(ValidationException::class, 'This profile is already blocked.');
});

it('unblocks a profile with the re-consent reason without reactivating accounts', function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    $profile = makeProfile(blockStatus: 'BLOCKED');
    $user = makeLinkedUser($profile);
    [$adminAccount, $staffAccount, $donorAccount] = makeAllAccounts($user, suspended: true);

    Livewire::test(ViewAccount::class, ['record' => $profile->id])
        ->callAction('unblockProfile')
        ->assertHasNoActionErrors()
        ->assertOk();

    $fresh = $profile->fresh();

    expect($fresh->block_status)->toBe(ProfileBlockStatus::Active)
        ->and($fresh->version)->toBe(2)
        ->and($adminAccount->fresh()->suspended)->toBeTrue()
        ->and($staffAccount->fresh()->suspended)->toBeTrue()
        ->and($donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Suspended);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'PROFILE_UNBLOCKED'))
        ->firstOrFail();

    $notification = Notification::query()->firstOrFail();

    expect($audit->subject_type)->toBe('profiles')
        ->and($audit->subject_id)->toBe($profile->id)
        ->and($audit->actor_role)->toBe(AccountRole::AppAdministrator)
        ->and($audit->details['reason'])->toBe('re_consent')
        ->and($notification->type()->firstOrFail()->code)->toBe('PROFILE_UNBLOCKED')
        ->and($notification->notification)->toEqualCanonicalizing([
            'profile_id' => $profile->id,
            'reason' => 're_consent',
        ])
        ->and(NotificationAudience::count())->toBe(1)
        ->and(NotificationAudience::query()->firstOrFail()->user_id)->toBe($user->id)
        ->and(NotificationAudience::query()->firstOrFail()->role)->toBe(AccountRole::All);
});

it('hides the unblock action on an active profile', function (): void {
    $profile = makeProfile();
    makeLinkedUser($profile);

    Livewire::test(ViewAccount::class, ['record' => $profile->id])
        ->assertActionHidden('unblockProfile');
});

it('rejects unblocking an active profile', function (): void {
    $profile = makeProfile();

    expect(fn () => app(UnblockProfileAction::class)->handle($profile, 're_consent'))
        ->toThrow(ValidationException::class, 'This profile is not blocked.');
});

it('accepts resumed_processing from a facility staff actor (D7)', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');
    makeLinkedUser($profile);

    $staff = User::factory()->create(['password' => bcrypt('password'), 'status' => 'VERIFIED']);
    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $staff->id,
        'role' => 'STAFF',
        'created_at' => now(),
    ]);

    app(UnblockProfileAction::class)->handle($profile, 'resumed_processing', actor: $staff);

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'PROFILE_UNBLOCKED'))
        ->firstOrFail();

    expect($audit->details['reason'])->toBe('resumed_processing')
        ->and($audit->actor_id)->toBe($staff->id)
        ->and(Notification::query()->count())->toBe(0);
});

it('refuses resumed_processing from an app admin (D7 pairing)', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');

    $admin = User::factory()->create(['password' => bcrypt('password'), 'status' => 'VERIFIED']);
    expect(fn () => app(UnblockProfileAction::class)->handle($profile, 'resumed_processing', actor: $admin))
        ->toThrow(ValidationException::class, 'Only facility staff may unblock a profile for resumed processing.');

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked)
        ->and(Audit::query()->count())->toBe(0);
});

it('refuses re_consent from facility staff (D7 pairing)', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');

    $staff = User::factory()->create(['password' => bcrypt('password'), 'status' => 'VERIFIED']);
    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $staff->id,
        'role' => 'STAFF',
        'created_at' => now(),
    ]);

    expect(fn () => app(UnblockProfileAction::class)->handle($profile, 're_consent', actor: $staff))
        ->toThrow(ValidationException::class, 'You may not unblock this profile for re-consent.');

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked)
        ->and(Audit::query()->count())->toBe(0);
});

it('refuses to unblock without an authenticated actor', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');

    auth()->logout();

    expect(fn () => app(UnblockProfileAction::class)->handle($profile, 're_consent'))
        ->toThrow(ValidationException::class, 'Unblocking a profile requires an authenticated actor.');

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked)
        ->and(Audit::query()->count())->toBe(0);
});

it('unblocks from the details page on a plain confirmation, always as re-consent (decision D7)', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');
    makeLinkedUser($profile);

    Livewire::test(ViewAccount::class, ['record' => $profile->id])
        ->callAction('unblockProfile')
        ->assertHasNoActionErrors();

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PROFILE_UNBLOCKED'))->firstOrFail();

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active)
        ->and($audit->details['reason'])->toBe('re_consent');
});

it('lets whoever may register people unblock for registration, without telling the person (R2.3)', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');
    $staff = User::factory()->create(['password' => bcrypt('password'), 'status' => 'VERIFIED']);
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $staff->id, 'role' => 'ADMINISTRATOR', 'created_at' => now()]);

    app(UnblockProfileAction::class)->handle($profile, 'registration', actor: $staff->fresh());

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'PROFILE_UNBLOCKED'))->firstOrFail();

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active)
        ->and($audit->details['reason'])->toBe('registration')
        ->and(Notification::query()->count())->toBe(0);
});

it('refuses an unblock for registration from someone who may not register people (R2.3)', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');
    $nobody = User::factory()->create(['password' => bcrypt('password'), 'status' => 'VERIFIED']);

    expect(fn () => app(UnblockProfileAction::class)->handle($profile, 'registration', actor: $nobody))
        ->toThrow(ValidationException::class, 'may register people');

    expect($profile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked);
});

it('refuses an unknown unblock reason (R2.3)', function (): void {
    $profile = makeProfile(blockStatus: 'BLOCKED');

    expect(fn () => app(UnblockProfileAction::class)->handle($profile, 'because', actor: auth()->user()))
        ->toThrow(ValidationException::class, 'invalid');
});

it('leaves a blocked person read-only, with Unblock the only change offered (R2.2)', function (): void {
    $profile = makeProfile();
    $user = makeLinkedUser($profile);
    DonorAccount::factory()->create(['user_id' => $user->id]);
    app(BlockProfileAction::class)->handle($profile);
    $profile = $profile->fresh();

    $rules = app(ManageableAccounts::class);
    $admin = Filament::auth()->user();

    expect($rules->canEditProfile($admin, $profile))->toBeFalse()
        ->and($rules->canManage($admin, $user->fresh()))->toBeFalse()
        ->and($rules->canAddAnyAccess($admin, $user->fresh()))->toBeFalse()
        ->and($rules->canManageDonorAccess($admin, $user->fresh()))->toBeFalse()
        ->and($rules->canViewProfile($admin, $profile))->toBeTrue();

    Livewire::test(ViewAccount::class, ['record' => $profile->id])
        ->assertActionHidden('editProfile')
        ->assertActionHidden('addAccess')
        ->assertActionHidden('sendLink')
        ->assertActionHidden('blockProfile')
        ->assertActionVisible('unblockProfile');
});

it('does not let an app admin reach a blocked person with no account, which is the blood bank\'s (R2.2)', function (): void {
    $profile = makeProfile('BLOCKED');
    $rules = app(ManageableAccounts::class);

    expect($rules->canViewProfile(Filament::auth()->user(), $profile))->toBeFalse()
        ->and($rules->canEditProfile(Filament::auth()->user(), $profile))->toBeFalse();
});
