<?php

use App\Http\Middleware\EnsureFacilityIsActive;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

function createTenantFacility(string $displayName = 'Ormoc Blood Bank', string $status = 'ACTIVE'): BsfVerified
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

function createTenantStaffMember(BsfVerified $tenant, string $role = 'ADMINISTRATOR'): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        // Both panel gates default open, so without these the tenant-settling
        // redirect is never reached.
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

function trustDevice(User $user): string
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

it('lists the single active facility as the staff member tenant', function (): void {
    $panel = Filament::getPanel('facility');
    $tenant = createTenantFacility();
    $staff = createTenantStaffMember($tenant);

    expect($staff->getTenants($panel))->toHaveCount(1)
        ->and($staff->getTenants($panel)[0]->is($tenant))->toBeTrue();
});

it('exposes no tenants outside the facility panel', function (): void {
    $tenant = createTenantFacility();
    $staff = createTenantStaffMember($tenant);

    expect($staff->getTenants(Filament::getPanel('admin')))->toBe([]);
});

it('exposes no tenant once the facility is suspended or decommissioned', function (): void {
    $facilities = [
        'Suspended Blood Bank' => 'SUSPENDED',
        'Decommissioned Blood Bank' => 'DECOMMISSIONED',
    ];

    foreach ($facilities as $displayName => $status) {
        $tenant = createTenantFacility($displayName, $status);
        $staff = createTenantStaffMember($tenant);

        expect($staff->getTenants(Filament::getPanel('facility')))->toBe([]);
    }
});

it('exposes no tenant once the staff account is suspended', function (): void {
    $tenant = createTenantFacility();
    $staff = createTenantStaffMember($tenant);
    $staff->bsfStaffAccount->update(['suspended' => true]);
    $staff->unsetRelation('bsfStaffAccount');

    expect($staff->getTenants(Filament::getPanel('facility')))->toBe([]);
});

it('grants a staff member access to their own active facility', function (): void {
    $panel = Filament::getPanel('facility');
    $tenant = createTenantFacility();
    $staff = createTenantStaffMember($tenant);

    expect($staff->canAccessTenant($tenant))->toBeTrue()
        ->and($staff->canAccessPanel($panel))->toBeTrue();
});

it('denies tenant access once the staff account is suspended', function (): void {
    $panel = Filament::getPanel('facility');
    $tenant = createTenantFacility();
    $staff = createTenantStaffMember($tenant);
    $staff->bsfStaffAccount->update(['suspended' => true]);
    $staff->unsetRelation('bsfStaffAccount');

    expect($staff->canAccessTenant($tenant))->toBeFalse()
        ->and($staff->canAccessPanel($panel))->toBeFalse();
});

it('denies tenant access once the facility is suspended or decommissioned', function (): void {
    $facilities = [
        'Suspended Blood Bank' => 'SUSPENDED',
        'Decommissioned Blood Bank' => 'DECOMMISSIONED',
    ];

    foreach ($facilities as $displayName => $status) {
        $tenant = createTenantFacility($displayName, $status);
        $staff = createTenantStaffMember($tenant);

        expect($staff->canAccessTenant($tenant))->toBeFalse()
            ->and($staff->canAccessPanel(Filament::getPanel('facility')))->toBeFalse();
    }
});

it('denies staff of one facility access to another facility tenant', function (): void {
    $panel = Filament::getPanel('facility');
    $ownTenant = createTenantFacility('Ormoc Blood Bank');
    $otherTenant = createTenantFacility('Palo Sub-Station');
    $staff = createTenantStaffMember($ownTenant);

    expect($staff->canAccessTenant($otherTenant))->toBeFalse()
        ->and($staff->canAccessTenant($ownTenant))->toBeTrue();
});

it('shows facility administration links in the tenant menu without registration', function (): void {
    $panel = Filament::getPanel('facility');
    $tenant = createTenantFacility();
    $staff = createTenantStaffMember($tenant);

    Auth::guard('facility')->login($staff);
    Filament::setCurrentPanel($panel);
    Filament::setTenant($tenant);

    $menuItems = collect($panel->getTenantMenuItems())
        ->keyBy(fn (Action $action): string => $action->getName());

    expect($menuItems->keys()->all())->toContain('unverifiedFacilities')
        ->and($menuItems->get('unverifiedFacilities')->getLabel())->toBe('Unverified facilities')
        // Staff are managed from the Accounts page now, not from the tenant menu.
        ->and($menuItems->keys()->all())->not->toContain('staffAccounts', 'register');
});

it('lets tenant requests through while the facility is active', function (): void {
    $tenant = createTenantFacility();
    $staff = createTenantStaffMember($tenant);

    Auth::guard('facility')->login($staff);
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);

    $request = Request::create('/facility/1', 'GET');
    $request->setLaravelSession(app('session.store'));
    $response = (new EnsureFacilityIsActive)->handle($request, fn (): Response => response('ok'));

    expect($response->getStatusCode())->toBe(200)
        ->and(Auth::guard('facility')->check())->toBeTrue();
});

it('settles authenticated staff into a facility dashboard without a redirect loop', function (): void {
    $tenant = createTenantFacility();
    $staff = createTenantStaffMember($tenant);
    $deviceId = trustDevice($staff);

    Auth::guard('facility')->login($staff);

    $this->withCookie('device_id', $deviceId)->get('/facility')
        ->assertRedirect(url('/facility/'.$tenant->slug));

    $this->withCookie('device_id', $deviceId)->get('/facility/'.$tenant->slug)
        ->assertOk();
});

it('sends staff to their own facility home when they open an address inside another facility (R1.6)', function (): void {
    $own = createTenantFacility();
    $other = createTenantFacility('Other Blood Bank');
    $staff = createTenantStaffMember($own);
    $deviceId = trustDevice($staff);

    Auth::guard('facility')->login($staff);

    $this->withCookie('device_id', $deviceId)->get('/facility/'.$other->slug.'/accept-terms')
        ->assertRedirect(url('/facility/'.$own->slug));

    $this->withCookie('device_id', $deviceId)->get('/facility/missing-facility-slug')
        ->assertRedirect(url('/facility/'.$own->slug));
});

it('signs staff out on their next page once their facility is suspended, instead of leaving them on a refusal (R1.14)', function (): void {
    $tenant = createTenantFacility();
    $staff = createTenantStaffMember($tenant);
    $deviceId = trustDevice($staff);

    Auth::guard('facility')->login($staff);
    DB::table('bsf_verified')->where('id', $tenant->id)->update(['status' => 'SUSPENDED']);

    $this->withCookie('device_id', $deviceId)->get('/facility/'.$tenant->slug)
        ->assertRedirect(route('filament.facility.auth.login'));

    expect(Auth::guard('facility')->check())->toBeFalse();
});

it('logs the staff member out and redirects to login once the facility is inactive', function (): void {
    $tenant = createTenantFacility(status: 'SUSPENDED');
    $staff = createTenantStaffMember($tenant);

    Auth::guard('facility')->login($staff);
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($tenant);

    $request = Request::create('/facility/1', 'GET');
    $request->setLaravelSession(app('session.store'));
    $response = (new EnsureFacilityIsActive)->handle($request, fn (): Response => response('ok'));

    expect($response)->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getTargetUrl())->toContain('/facility/login')
        ->and(Auth::guard('facility')->check())->toBeFalse();
});
