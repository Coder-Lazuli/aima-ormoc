<?php

use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Cache::flush();
});
function makeMiddlewareFacilityTenant(string $displayName = 'Ormoc Blood Bank', string $status = 'ACTIVE'): BsfVerified
{
    $verified = BsfVerified::factory()->create([
        'kind' => 'BLOOD_BANK',
        'status' => $status,
        'display_name' => $displayName,
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ]);

    return $verified->fresh();
}

function makeMiddlewareStaffMember(BsfVerified $tenant, string $role = 'ADMINISTRATOR'): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);
    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $tenant->id,
        'role' => $role,
        'suspended' => false,
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function makeMiddlewareAppAdmin(): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);

    return $user->fresh();
}

function trustDeviceForMiddleware(User $user): string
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

it('invalidates an authenticated facility request that carries no device cookie', function (): void {
    $tenant = makeMiddlewareFacilityTenant();
    $staff = makeMiddlewareStaffMember($tenant);
    $sessionIdBefore = app('session.store')->getId();

    Auth::guard('facility')->login($staff);

    $this->get('/facility/'.$tenant->slug)
        ->assertRedirect(url('/facility/login'));

    expect(Auth::guard('facility')->check())->toBeFalse()
        ->and(app('session.store')->getId())->not->toBe($sessionIdBefore);
});

it('invalidates an authenticated facility request from an untrusted device', function (): void {
    $tenant = makeMiddlewareFacilityTenant();
    $staff = makeMiddlewareStaffMember($tenant);

    Auth::guard('facility')->login($staff);

    $this->withCookie('device_id', (string) Str::uuid())->get('/facility/'.$tenant->slug)
        ->assertRedirect(url('/facility/login'));

    expect(Auth::guard('facility')->check())->toBeFalse();
});

it('allows a facility request from a trusted device', function (): void {
    $tenant = makeMiddlewareFacilityTenant();
    $staff = makeMiddlewareStaffMember($tenant);
    $deviceId = trustDeviceForMiddleware($staff);

    Auth::guard('facility')->login($staff);

    $this->withCookie('device_id', $deviceId)->get('/facility/'.$tenant->slug)
        ->assertOk();

    expect(Auth::guard('facility')->check())->toBeTrue();
});

it('sends an untrusted admin request on the web dashboard back to the login screen', function (): void {
    $admin = makeMiddlewareAppAdmin();

    Auth::login($admin);

    $this->get('/dashboard')
        ->assertRedirect(url('/admin/login'));

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('allows a trusted admin device on the web dashboard', function (): void {
    $admin = makeMiddlewareAppAdmin();
    $deviceId = trustDeviceForMiddleware($admin);

    Auth::login($admin);

    $this->withCookie('device_id', $deviceId)->get('/dashboard')
        ->assertOk();

    expect(Auth::guard('web')->check())->toBeTrue();
});
