<?php

use App\Auth\Responses\RequirePasswordChangeLoginResponse;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/*
 * R1.15 Ã¢â‚¬â€ the Terms & Conditions gate on the facility panel.
 *
 * The gate and the acceptance page were registered for /admin/ only, so BSF
 * staff with users.termsconditions_consented = false logged straight into the
 * panel without ever seeing the document, while app admins were held at it.
 * These tests pin the facility side of the same gate.
 *
 * Note the acceptance route is tenant-scoped (facility/{tenant}/accept-terms)
 * because it is registered as a panel Page rather than an auth page, so these
 * assertions deliberately do not assert a bare /facility/accept-terms path.
 */

function facilityForTerms(): BsfVerified
{
    return BsfVerified::factory()->create([
        'kind' => 'BLOOD_STATION',
        'status' => 'ACTIVE',
        'display_name' => 'Ormoc Blood Bank',
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ])->fresh();
}

function staffUnconsentedOn(BsfVerified $facility): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        'require_pw_change' => false,
        'termsconditions_consented' => false,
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

it('sends an unconsented BSF staff member to the terms screen instead of the panel', function (): void {
    $facility = facilityForTerms();
    $staff = staffUnconsentedOn($facility);

    $this->actingAs($staff, 'facility')
        ->withCookie('device_id', trustDeviceFor($staff));

    $response = $this->get("/facility/{$facility->slug}");

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('accept-terms');
});

it('lets a BSF staff member who already consented reach the panel', function (): void {
    $facility = facilityForTerms();
    $staff = staffUnconsentedOn($facility);
    $staff->forceFill(['termsconditions_consented' => true])->save();

    $this->actingAs($staff->fresh(), 'facility')
        ->withCookie('device_id', trustDeviceFor($staff));

    $this->get("/facility/{$facility->slug}")->assertOk();
});

it('still lets an unconsented BSF staff member sign out', function (): void {
    // The terms gate runs ahead of logout on this panel too, so the exemption
    // has to hold here or a user who has not accepted would be trapped.
    $facility = facilityForTerms();
    $staff = staffUnconsentedOn($facility);

    $this->actingAs($staff, 'facility');

    $response = $this->post('/facility/logout');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->not->toContain('accept-terms');
    expect(auth('facility')->check())->toBeFalse();
});

/**
 * Exercises the redirect the login response builds for a user with both flags
 * set, which is where the tenant-scoped accept-terms route was being asked for
 * with no tenant in scope.
 */
it('builds a resolvable terms url from the login response when both gates are pending', function (): void {
    $facility = facilityForTerms();
    $staff = staffUnconsentedOn($facility);
    $staff->forceFill([
        'require_pw_change' => true,
        'termsconditions_consented' => false,
    ])->save();

    Contact::create([
        'contact' => 'both-flags@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $staff->id,
        'verified_at' => now(),
        'created_at' => now(),
    ]);

    $this->actingAs($staff->fresh(), 'facility')
        ->withCookie('device_id', trustDeviceFor($staff));

    // Without this the facade resolves the default (admin) panel and the
    // facility-specific failure is never reached.
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('facility'));

    $response = (new RequirePasswordChangeLoginResponse)
        ->toResponse(request());

    // Assert the destination, not just the status: a 302 to a URL that would
    // itself 404 would still satisfy a status-only check.
    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toContain('/accept-terms')
        ->and($response->headers->get('Location'))->toContain($facility->slug);
});

/**
 * Reloading the terms screen itself while the password gate is also pending.
 * This is the exact reproduction of the reported error: the browser sits on
 * facility/{tenant}/accept-terms and both gates evaluate that same request.
 */
/**
 * No redirect ping-pong between the two gates.
 *
 * The terms gate sends an unconsented user to /facility/{tenant}/accept-terms.
 * The password gate then has to recognise that path as its own exempt target Ã¢â‚¬â€
 * it does NOT match a literal "{panel}/accept-terms" comparison, because the
 * real route carries a {tenant} segment. When the comparison fails, the password
 * gate redirects to the profile screen, whose path is not the terms path either,
 * and the two gates bounce the browser between each other until the browser
 * gives up with "redirected you too many times".
 *
 * Each hop is asserted to land on the terms screen, so a loop fails the test
 * rather than merely being slow.
 */
it('does not bounce between the terms and password gates', function (): void {
    $facility = facilityForTerms();
    $staff = staffUnconsentedOn($facility);
    $staff->forceFill([
        'require_pw_change' => true,
        'termsconditions_consented' => false,
    ])->save();

    $this->actingAs($staff->fresh(), 'facility')
        ->withCookie('device_id', trustDeviceFor($staff));

    // Starting anywhere in the panel must converge on the terms screen and
    // stay there, rather than alternating with the profile screen.
    $paths = ["/facility/{$facility->slug}", '/facility/profile'];

    foreach ($paths as $start) {
        $response = $this->get($start);

        // Two hops is the most this flow should ever need; a loop needs more.
        for ($hop = 0; $hop < 3; $hop++) {
            if (! $response->isRedirect()) {
                break;
            }

            $location = $response->headers->get('Location');

            expect($location)->toContain('accept-terms');

            $response = $this->get(parse_url($location, PHP_URL_PATH));
        }

        expect($response->status())->toBe(200);
    }
});

/**
 * Parity: the first-login gate sequence must be identical on both panels.
 *
 * The facility panel's terms page is tenant-scoped
 * (facility/{tenant}/accept-terms) while the admin panel's is not
 * (admin/accept-terms), and that path difference alone produced three separate
 * bugs. This walks the real request chain for each panel and asserts the same
 * observable outcome: exactly one redirect, onto the terms screen, which then
 * renders. More than one hop means the gates are bouncing; zero means nothing
 * gated the user at all.
 */
it('runs the same first-login gate sequence on both panels', function (): void {
    $facility = facilityForTerms();

    $start = [];

    $start['admin'] = (function () {
        $user = User::factory()->withAppAdmin()->create([
            'password' => bcrypt('password'),
            'status' => 'UNVERIFIED',
            'require_pw_change' => true,
            'termsconditions_consented' => false,
        ])->fresh();

        $this->actingAs($user, 'web')
            ->withCookie('device_id', trustDeviceFor($user));

        return '/admin';
    })();

    $start['facility'] = (function () use ($facility) {
        $user = staffUnconsentedOn($facility);
        $user->forceFill(['require_pw_change' => true, 'termsconditions_consented' => false])->save();

        $this->actingAs($user->fresh(), 'facility')
            ->withCookie('device_id', trustDeviceFor($user));

        return "/facility/{$facility->slug}";
    })();

    $hopsByPanel = [];

    foreach ($start as $panel => $path) {
        Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel($panel));

        $response = $this->get($path);
        $hops = 0;

        while ($response->isRedirect() && $hops < 3) {
            $hops++;
            $response = $this->get(parse_url($response->headers->get('Location'), PHP_URL_PATH));
        }

        expect($hops)->toBe(1, "panel: {$panel}");
        expect($response->status())->toBe(200, "panel: {$panel}");

        $hopsByPanel[$panel] = $hops;
    }

    expect($hopsByPanel['admin'])->toBe($hopsByPanel['facility']);
});

/**
 * The gate screens (forced password change, Terms acceptance) must not render
 * the database-notifications trigger.
 *
 * That trigger is declared per panel and Filament offers no per-page switch, so
 * both screens use the dedicated gate layout instead of Filament's simple one.
 * Asserted on the rendered markup rather than on the layout name, because what
 * matters is the absence of the bell, not how it is achieved.
 */
/**
 * Mark a device trusted so VerifyDeviceTrust (R1.6) does not log the user out
 * ahead of the gate actually under test.
 */
function trustDeviceFor(User $user): string
{
    $deviceId = 'terms-test-device-'.$user->id;

    UserTrustedDevice::query()->create([
        'user_id' => $user->id,
        'device_id' => $deviceId,
        'label' => 'Test device',
        'trusted_at' => now(),
    ]);

    Cache::flush();

    return $deviceId;
}
