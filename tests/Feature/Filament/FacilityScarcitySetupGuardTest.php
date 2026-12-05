<?php

use App\Actions\ConfirmScarcitySetupAction;
use App\Actions\ProvisionScarcityThresholdsAction;
use App\Filament\Facility\Resources\ScarcityThresholds\Pages\ListScarcityThresholds;
use App\Models\BsfScarcityThreshold;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * R5.4 — the first-login scarcity setup hold.
 *
 * A new or seeded facility has scarcity_configured off. Its administrator is
 * held at the scarcity thresholds page until they finish setup; staff are not,
 * since they cannot configure anything. The hold runs after the auth gates
 * (device trust, terms, password change), which these fixtures already satisfy.
 */

function setupFacility(bool $configured = false): BsfVerified
{
    $facility = BsfVerified::factory()->bloodBank()->create([
        'display_name' => 'Setup Guard Bank',
        'scarcity_configured' => $configured,
    ])->fresh();

    app(ProvisionScarcityThresholdsAction::class)->handle($facility);

    return $facility;
}

function setupStaff(BsfVerified $facility, string $role): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'verified_at' => now(),
        'require_pw_change' => false,
        'termsconditions_consented' => true,
    ]);

    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role,
        'suspended' => false,
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function signInAs(User $user): void
{
    $deviceId = 'scarcity-setup-device-'.$user->id;

    UserTrustedDevice::query()->create([
        'user_id' => $user->id,
        'device_id' => $deviceId,
        'platform' => 'WEB',
        'label' => 'Test device',
        'trusted_at' => now(),
    ]);

    Cache::flush();

    test()->actingAs($user, 'facility')->withCookie('device_id', $deviceId);
}

it('holds an administrator of an unconfigured facility at the scarcity page (R5.4)', function (): void {
    $facility = setupFacility();
    signInAs(setupStaff($facility, 'ADMINISTRATOR'));

    $response = $this->get("/facility/{$facility->slug}");

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('scarcity-thresholds');
});

it('holds every other tenant page too, not only the dashboard (R5.4)', function (): void {
    $facility = setupFacility();
    signInAs(setupStaff($facility, 'ADMINISTRATOR'));

    $response = $this->get("/facility/{$facility->slug}/blood-units");

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('scarcity-thresholds');
});

it('lets the administrator reach the scarcity page itself, with the finish control (R5.4)', function (): void {
    $facility = setupFacility();
    signInAs(setupStaff($facility, 'ADMINISTRATOR'));

    $this->get("/facility/{$facility->slug}/scarcity-thresholds")
        ->assertOk()
        ->assertSee('Save and finish setup')
        ->assertSee('Finish setting up this facility');
});

it('does not hold a plain staff member of an unconfigured facility (R5.4)', function (): void {
    $facility = setupFacility();
    signInAs(setupStaff($facility, 'STAFF'));

    $this->get("/facility/{$facility->slug}")->assertOk();
});

it('does not hold an administrator once the facility is configured (R5.4)', function (): void {
    $facility = setupFacility(configured: true);
    signInAs(setupStaff($facility, 'ADMINISTRATOR'));

    $this->get("/facility/{$facility->slug}")->assertOk();
});

it('still lets a held administrator sign out (R5.4)', function (): void {
    $facility = setupFacility();
    $admin = setupStaff($facility, 'ADMINISTRATOR');
    $this->actingAs($admin, 'facility');

    $response = $this->post('/facility/logout');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->not->toContain('scarcity-thresholds')
        ->and(auth('facility')->check())->toBeFalse();
});

it('releases the hold when the administrator finishes setup, keeping the defaults (R5.4)', function (): void {
    $facility = setupFacility();
    $admin = setupStaff($facility, 'ADMINISTRATOR');

    Auth::guard('facility')->login($admin);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($facility);

    Livewire::test(ListScarcityThresholds::class)->call('finishSetup');

    expect($facility->fresh()->scarcity_configured)->toBeTrue();
});

it('writes staged changes and then confirms when finishing setup (R5.4)', function (): void {
    $facility = setupFacility();
    $admin = setupStaff($facility, 'ADMINISTRATOR');

    Auth::guard('facility')->login($admin);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($facility);

    $row = BsfScarcityThreshold::query()->where('bsf_verified_id', $facility->id)->firstOrFail();

    Livewire::test(ListScarcityThresholds::class)->call('finishSetup', [$row->getKey() => 7]);

    expect($row->fresh()->threshold)->toBe(7)
        ->and($facility->fresh()->scarcity_configured)->toBeTrue();
});

it('does not confirm when the staged save is refused (R5.4)', function (): void {
    $facility = setupFacility();
    $admin = setupStaff($facility, 'ADMINISTRATOR');

    Auth::guard('facility')->login($admin);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($facility);

    $row = BsfScarcityThreshold::query()->where('bsf_verified_id', $facility->id)->firstOrFail();

    Livewire::test(ListScarcityThresholds::class)->call('finishSetup', [$row->getKey() => -3]);

    expect($facility->fresh()->scarcity_configured)->toBeFalse();
});

it('refuses a plain staff account finishing the setup (R5.4)', function (): void {
    $facility = setupFacility();
    $staff = setupStaff($facility, 'STAFF');

    expect(fn () => app(ConfirmScarcitySetupAction::class)->handle($staff->bsfStaffAccount))
        ->toThrow(AuthorizationException::class);

    expect($facility->fresh()->scarcity_configured)->toBeFalse();
});

it('does not touch the facility record audit fields when confirming (R5.4)', function (): void {
    $facility = setupFacility();
    $admin = setupStaff($facility, 'ADMINISTRATOR');
    $before = [$facility->updated_by, $facility->version];

    app(ConfirmScarcitySetupAction::class)->handle($admin->bsfStaffAccount);

    $after = $facility->fresh();

    expect([$after->updated_by, $after->version])->toBe($before)
        ->and($after->scarcity_configured)->toBeTrue();
});

it('does not loop an unconsented administrator between the terms gate and the setup hold (R5.4)', function (): void {
    $facility = setupFacility();
    $admin = setupStaff($facility, 'ADMINISTRATOR');
    $admin->forceFill(['termsconditions_consented' => false])->save();
    signInAs($admin->fresh());

    // The terms page is a tenant route; the hold must not redirect away from it.
    $this->get("/facility/{$facility->slug}/accept-terms")->assertOk();

    $response = $this->get("/facility/{$facility->slug}");

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('accept-terms')
        ->and($response->headers->get('Location'))->not->toContain('scarcity-thresholds');
});

it('stands aside for a pending forced password change (R5.4)', function (): void {
    $facility = setupFacility();
    $admin = setupStaff($facility, 'ADMINISTRATOR');
    $admin->forceFill(['require_pw_change' => true])->save();
    signInAs($admin->fresh());

    $response = $this->get("/facility/{$facility->slug}");

    $response->assertRedirect();
    expect($response->headers->get('Location'))->not->toContain('scarcity-thresholds');
});

it('holds the administrator at the scarcity page only after terms and password are done (R5.4)', function (): void {
    $facility = setupFacility();
    $admin = setupStaff($facility, 'ADMINISTRATOR');
    signInAs($admin);

    $first = $this->get("/facility/{$facility->slug}");
    $second = $this->get($first->headers->get('Location'));

    // One redirect to the setup page, which then renders: no chain, no loop.
    expect($first->headers->get('Location'))->toContain('scarcity-thresholds');
    $second->assertOk();
});
