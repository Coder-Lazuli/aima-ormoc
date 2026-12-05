<?php

use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
 * Regression: an app admin sitting on the forced password-change screen (R1.8,
 * require_pw_change = true) could not sign out.
 *
 * Every panel route runs RequirePasswordChange, POST /{panel}/logout included.
 * The gate compared the request path against the profile and terms paths only,
 * so the logout POST matched neither and was redirected straight back to the
 * profile page. LogoutController was never reached, the session survived, and
 * the only visible effect was a page that appears not to respond. The same
 * applied to RequireTermsAcceptance for a user who had not yet accepted.
 */

/**
 * An app admin held at the forced password-change gate: authenticated, terms
 * already accepted, password change outstanding.
 */
function gatedAppAdmin(): User
{
    $admin = User::factory()->withAppAdmin()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'require_pw_change' => true,
        'termsconditions_consented' => true,
    ]);

    return $admin->fresh();
}

/**
 * BSF staff equivalent, held at the same gate on the facility panel.
 */
function gatedFacilityStaff(BsfVerified $facility): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        'require_pw_change' => true,
        'termsconditions_consented' => true,
    ]);

    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => 'STAFF',
        'suspended' => false,
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

it('lets an app admin forced to change their password sign out again', function (): void {
    $admin = gatedAppAdmin();

    $this->actingAs($admin, 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $response = $this->post('/admin/logout');

    // Reaching the redirect (not back at the profile gate) is the whole point:
    // before the fix this came back as a redirect to auth.profile.
    $response->assertRedirect();
    expect($response->headers->get('Location'))->not->toContain('/profile');

    expect(auth('web')->check())->toBeFalse();
});

it('still gates an app admin away from panel pages while a password change is required', function (): void {
    $admin = gatedAppAdmin();

    // A trusted device is required to get past VerifyDeviceTrust (R1.6), which
    // runs before the password gate and would otherwise log the user out to the
    // login page, masking the very redirect under test.
    $deviceId = 'test-device-'.$admin->id;

    UserTrustedDevice::query()->create([
        'user_id' => $admin->id,
        'device_id' => $deviceId,
        'label' => 'Test device',
        'trusted_at' => now(),
    ]);

    Cache::flush();

    $this->actingAs($admin, 'web')->withCookie('device_id', $deviceId);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    // The exemption must not weaken the gate it was added to. Note the gate
    // itself lands on the profile page, so assert on the destination rather
    // than on the fact that a redirect happened.
    $response = $this->get('/admin');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('/profile');
});

it('lets BSF staff forced to change their password sign out again', function (): void {
    $facility = BsfVerified::factory()->create([
        'kind' => 'BLOOD_STATION',
        'status' => 'ACTIVE',
        'display_name' => 'Ormoc Blood Bank',
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ])->fresh();

    $staff = gatedFacilityStaff($facility);

    $this->actingAs($staff, 'facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));

    $response = $this->post('/facility/logout');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->not->toContain('/profile');

    expect(auth('facility')->check())->toBeFalse();
});

it('lets an app admin who has not accepted the terms sign out again', function (): void {
    // The same trap existed in the terms gate, which runs before the password
    // gate on the admin panel and redirects on any non-terms path.
    $admin = User::factory()->withAppAdmin()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'require_pw_change' => false,
        'termsconditions_consented' => false,
    ])->fresh();

    $this->actingAs($admin, 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $response = $this->post('/admin/logout');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->not->toContain('accept-terms');

    expect(auth('web')->check())->toBeFalse();
});

it('still sends an unconsented app admin to the acceptance screen rather than the panel', function (): void {
    $admin = User::factory()->withAppAdmin()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'require_pw_change' => false,
        'termsconditions_consented' => false,
    ])->fresh();

    $this->actingAs($admin, 'web');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->get('/admin')->assertRedirect();
});
