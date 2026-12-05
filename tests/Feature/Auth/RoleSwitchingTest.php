<?php

use App\Http\Middleware\EnsureActiveRoleIsValid;
use App\Models\AppAdminAccount;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Profile;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\Auth\RoleAccountResolver;
use Filament\Facades\Filament;
use Filament\Http\Middleware\SetUpPanel;
use Filament\Livewire\SimpleUserMenu;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {

    Route::middleware(['web', SetUpPanel::class.':admin', EnsureActiveRoleIsValid::class])
        ->get('/admin/role-check', fn (): string => 'ok');
    Route::middleware(['web', SetUpPanel::class.':facility', EnsureActiveRoleIsValid::class])
        ->get('/facility/role-check', fn (): string => 'ok');
});

function makeRoleUser(): User
{
    $profile = Profile::factory()->create([
        'first_name' => 'Test',
        'last_name' => 'User',
    ]);

    return User::factory()->create([
        'profile_id' => $profile->id,
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        // Both panel gates default to open (terms false, require_pw_change
        // true), so without these every request here is intercepted before it
        // can reach the role-switching behaviour under test.
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);
}

function grantAppAdmin(User $user, bool $suspended = false): AppAdminAccount
{
    // UserFactory already mints one admin account per user and
    // app_admin_accounts.user_id is unique, so configure that row instead of
    // inserting a second one.
    $account = AppAdminAccount::query()->where('user_id', $user->id)->first();

    if ($account === null) {
        $id = (string) Str::uuid();

        $account = new AppAdminAccount([
            'id' => $id,
            'user_id' => $user->id,
            'created_by' => $id,
            'updated_by' => $id,
        ]);
    }

    $account->suspended = $suspended;
    $account->save();

    return $account;
}

function makeRoleFacility(string $name = 'Ormoc Blood Bank'): BsfVerified
{

    return BsfVerified::factory()->create([
        'kind' => 'BLOOD_BANK',
        'status' => 'ACTIVE',
        'display_name' => $name,
    ]);
}

function grantFacilityStaff(
    User $user,
    BsfVerified $facility,
    string $role = 'ADMINISTRATOR',
    bool $suspended = false,
): BsfStaffAccount {
    return BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role,
        'suspended' => $suspended,
        'created_by' => $user->id,
        'updated_by' => $user->id,
    ]);
}

function trustRoleDevice(User $user): string
{
    $deviceId = (string) Str::uuid();

    UserTrustedDevice::create([
        'user_id' => $user->id,
        'device_id' => $deviceId,
        'platform' => 'WEB',
        'label' => 'Chrome on Windows',
        'trusted_at' => now(),
        'last_logged_in_at' => now(),
    ]);

    return $deviceId;
}

it('refreshes role options every time the switcher opens', function (): void {
    $user = makeRoleUser();
    grantAppAdmin($user);
    $staff = grantFacilityStaff($user, makeRoleFacility());

    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(SimpleUserMenu::class)
        ->mountAction('switchRole')
        ->assertActionMounted('switchRole');

    $resolver = app(RoleAccountResolver::class);

    expect($resolver->switchableOptions($user)->pluck('label')->all())
        ->toContain('App Administrator', 'BSF Administrator');

    $staff->update(['suspended' => true]);

    Livewire::test(SimpleUserMenu::class)
        ->mountAction('switchRole')
        ->assertActionMounted('switchRole');

    expect($resolver->switchableOptions($user)->pluck('label')->all())
        ->toContain('App Administrator')
        ->not->toContain('BSF Administrator');
});

it('shows the signed in person with a round fitted avatar in the role menu', function (): void {
    $user = makeRoleUser();
    grantAppAdmin($user);

    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(SimpleUserMenu::class)
        ->assertSee('TEST USER')
        ->assertSeeHtml('<img src="'.e($user->getFilamentAvatarUrl()).'" alt="" class="h-full w-full rounded-full object-cover">');
});

it('switches guards and records only presentational role state in the session', function (): void {
    $user = makeRoleUser();
    grantAppAdmin($user);
    $facility = makeRoleFacility();
    grantFacilityStaff($user, $facility);

    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(SimpleUserMenu::class)
        ->callAction('switchRole', ['role' => 'facility_staff'])
        ->assertRedirect(Filament::getPanel('facility')->getUrl($facility));

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(Auth::guard('facility')->check())->toBeTrue()
        ->and(session('active_role'))->toBe('facility_staff')
        ->and(session('active_role_permission_fingerprint'))->toContain($user->bsfStaffAccount->id);
});

it('rejects a role selection that became stale after the modal opened', function (): void {
    $user = makeRoleUser();
    grantAppAdmin($user);
    $staff = grantFacilityStaff($user, makeRoleFacility());

    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $component = Livewire::test(SimpleUserMenu::class)
        ->mountAction('switchRole')
        ->assertActionMounted('switchRole');

    $staff->update(['suspended' => true]);

    $component
        ->unmountAction()
        ->callAction('switchRole', ['role' => 'facility_staff'])
        ->assertHasActionErrors(['role']);

    expect(Auth::guard('web')->check())->toBeTrue()
        ->and(Auth::guard('facility')->check())->toBeFalse();
});

it('logs out immediately when opening the switcher finds no available roles', function (): void {
    $user = makeRoleUser();
    $admin = grantAppAdmin($user);

    Auth::login($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $component = Livewire::test(SimpleUserMenu::class)->assertOk();
    $admin->update(['suspended' => true]);

    $component
        ->mountAction('switchRole')
        ->assertRedirect(route('filament.admin.auth.login'));

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(session('active_role'))->toBeNull();
});

it('logs out and invalidates the session when the active admin account is suspended', function (): void {
    $user = makeRoleUser();
    $admin = grantAppAdmin($user);

    Auth::login($user);
    $sessionId = session()->getId();

    $admin->update(['suspended' => true]);
    Auth::forgetGuards();

    $this->get('/admin')
        ->assertRedirect(route('filament.admin.auth.login'));

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(session()->getId())->not->toBe($sessionId)
        ->and(session('active_role'))->toBeNull();
});

it('logs out and invalidates the session when the active facility account is suspended', function (): void {
    $user = makeRoleUser();
    $facility = makeRoleFacility();
    $staff = grantFacilityStaff($user, $facility);
    $deviceId = trustRoleDevice($user);

    Auth::guard('facility')->login($user);
    $sessionId = session()->getId();

    $staff->update(['suspended' => true]);
    Auth::forgetGuards();

    $this->withCookie('device_id', $deviceId)
        ->get('/facility/'.$facility->slug)
        ->assertRedirect(route('filament.facility.auth.login'));

    expect(Auth::guard('facility')->check())->toBeFalse()
        ->and(session()->getId())->not->toBe($sessionId)
        ->and(session('active_role'))->toBeNull();
});

it('does not interrupt an active role when an inactive role is suspended', function (): void {
    $user = makeRoleUser();
    grantAppAdmin($user);
    $staff = grantFacilityStaff($user, makeRoleFacility());

    Auth::login($user);

    $this->get('/admin/role-check')->assertOk();

    $staff->update(['suspended' => true]);
    Auth::forgetGuards();

    $this->get('/admin/role-check')->assertOk();

    expect(Auth::guard('web')->check())->toBeTrue()
        ->and(session('active_role'))->toBe('app_admin');
});

it('discards stale role state and redirects after the active facility tier changes', function (): void {
    $user = makeRoleUser();
    $facility = makeRoleFacility();
    $staff = grantFacilityStaff($user, $facility, 'ADMINISTRATOR');
    $deviceId = trustRoleDevice($user);

    Auth::guard('facility')->login($user);

    $this->withCookie('device_id', $deviceId)
        ->get('/facility/'.$facility->slug)
        ->assertOk();

    expect(session('active_role'))->toBe('facility_staff')
        ->and(session('active_role_permission_fingerprint'))->toContain('ADMINISTRATOR');

    $staff->update(['role' => 'STAFF']);
    Auth::forgetGuards();

    $this->withCookie('device_id', $deviceId)
        ->get('/facility/'.$facility->slug)
        ->assertRedirect(Filament::getPanel('facility')->getUrl($facility));

    expect(session('active_role'))->toBe('facility_staff')
        ->and(session('active_role_permission_fingerprint'))->toContain('STAFF')
        ->and(Auth::guard('facility')->check())->toBeTrue();
});

it('uses the panel route role rather than presentational session state for validation', function (): void {
    $user = makeRoleUser();
    grantAppAdmin($user);

    Auth::login($user);
    session()->put('active_role', 'facility_staff');
    session()->put('active_role_permission_fingerprint', 'stale');

    $this->get('/admin/role-check')->assertOk();

    expect(session('active_role'))->toBe('app_admin')
        ->and(session('active_role_permission_fingerprint'))->not->toBe('stale');
});
