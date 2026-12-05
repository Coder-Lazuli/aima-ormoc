<?php

use App\Enums\BloodUnitAction;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\RoleContext;
use App\Filament\Donor\Pages\DonorProfile\History;
use App\Filament\Donor\Pages\DonorProfile\Overview;
use App\Filament\Donor\Pages\Home;
use App\Filament\Donor\Pages\ReactivateAccount;
use App\Filament\Donor\Resources\OpenRequests\OpenRequestResource;
use App\Filament\Donor\Resources\OpenRequests\Pages\ListOpenRequests;
use App\Filament\Donor\Widgets\DonorHomeStats;
use App\Filament\Donor\Widgets\DonorVisitUpdates;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Audit;
use App\Models\BloodDrive;
use App\Models\BloodDriveWillingDonor;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Models\Contact;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\Auth\RoleAccountResolver;
use Carbon\Carbon;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Support\DonationAttemptTestSupport as DonorHomeFixtures;

/*
 * The donor panel: sign-in and the first-login gates.
 *
 * A donor is held to the SAME requirements as staff and admins — R1.15 Terms,
 * R1.8 forced password change, and the R1.6/R1.7 device-trust challenge — on a
 * separate `donor` guard. These tests pin that parity, because both failure
 * modes are silent: a donor who never sees the Terms screen, or a donor trapped
 * at a gate with no way to sign out.
 */

/**
 * A donor account with no staff/admin account — the plain single-role case.
 *
 * @return array<string, mixed>
 */
function donorWith(array $attributes = [], string $activeStatus = 'ACTIVE'): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        'require_pw_change' => false,
        'termsconditions_consented' => true,
        ...$attributes,
    ]);

    DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'active_status' => $activeStatus,
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

/**
 * Trust the device so VerifyDeviceTrust (R1.6) does not log the donor out
 * before the gate under test is reached.
 */
function trustDonorDevice(User $user): string
{
    $deviceId = 'donor-test-device-'.$user->id;

    UserTrustedDevice::query()->create([
        'user_id' => $user->id,
        'device_id' => $deviceId,
        'platform' => 'WEB',
        'trusted_at' => now(),
    ]);

    return $deviceId;
}

function donorCanAccessPanel(User $user): bool
{
    return $user->canAccessPanel(Filament::getPanel('donor'));
}

it('serves the donor login page to an anonymous visitor', function (): void {
    $this->get('/donor/login')
        ->assertOk()
        ->assertDontSee('aria-label="Bottom navigation"', escape: false);
});

it('refuses a suspended donor, and lets a deactivated one in only as far as the reactivation gate (R2.1)', function (): void {
    // A SUSPENDED donor has no panel to enter. A DEACTIVATED one can sign in, but is held on the
    // reactivation page (see below) until they confirm.
    $suspended = donorWith(activeStatus: 'SUSPENDED');
    $deactivated = donorWith(activeStatus: 'DEACTIVATED');
    $active = donorWith(activeStatus: 'ACTIVE');

    expect(donorCanAccessPanel($suspended))->toBeFalse()
        ->and(donorCanAccessPanel($deactivated))->toBeTrue()
        ->and(donorCanAccessPanel($active))->toBeTrue();
});

it('sends an unconsented donor to the terms screen instead of the panel', function (): void {
    // R1.15 parity: the gate is not admin/staff-only.
    $donor = donorWith(['termsconditions_consented' => false]);

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', trustDonorDevice($donor));

    $response = $this->get('/donor/home');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('accept-terms');
});

it('sends a donor with an outstanding forced password change to the profile gate', function (): void {
    // R1.8 parity, and only after Terms is out of the way — the two gates keep
    // the same ordering as the other panels.
    $donor = donorWith(['require_pw_change' => true]);

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', trustDonorDevice($donor));

    $response = $this->get('/donor/home');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('profile');
});

it('puts Terms before the forced password change for a donor with both outstanding', function (): void {
    $donor = donorWith([
        'termsconditions_consented' => false,
        'require_pw_change' => true,
    ]);

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', trustDonorDevice($donor));

    $response = $this->get('/donor/home');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('accept-terms');
});

it('still lets an unconsented donor sign out', function (): void {
    // The gate exemptions enumerate logout routes per panel. The donor route was
    // missing from that list, so a donor held at the Terms screen would have been
    // redirected straight back to it and trapped with no way out.
    //
    // Asserts the destination as well as the status: a bare assertRedirect()
    // also passes when the gate intercepts the POST and bounces to the Terms
    // screen, which is exactly the trap being guarded against.
    $donor = donorWith(['termsconditions_consented' => false]);

    $this->actingAs($donor, 'donor');

    $response = $this->post('/donor/logout');

    $response->assertRedirect();

    // Asserts the destination, not just the status. `auth.donor.check()` is
    // checked separately below because a request made without the panel's
    // middleware stack can leave the guard populated in the test harness even
    // though the logout POST itself succeeded — the redirect is the reliable
    // signal that LogoutController ran instead of a gate bouncing it.
    expect($response->headers->get('Location'))
        ->not->toContain('accept-terms')
        ->and($response->headers->get('Location'))->not->toContain('profile');

    expect(auth('donor')->check())->toBeFalse();
});

it('still lets a donor with an outstanding password change sign out', function (): void {
    $donor = donorWith(['require_pw_change' => true]);

    $this->actingAs($donor, 'donor');

    $this->post('/donor/logout')->assertRedirect();

    expect(auth('donor')->check())->toBeFalse();
});

it('offers the donor role in the switcher for an active donor account', function (): void {
    // R1.14: the switcher fetches live from donor_accounts. Donor was reserved
    // but returned null, so a dual-role person could not reach their donor view.
    $donor = donorWith();

    $contexts = app(RoleAccountResolver::class)
        ->switchableOptions($donor);

    $contexts = app(RoleAccountResolver::class)
        ->switchableOptions($donor)
        ->map(fn ($option) => $option->context);

    expect($contexts)->toContain(RoleContext::Donor);
});

it('omits the donor role from the switcher for a non-active donor account', function (): void {
    $donor = donorWith(activeStatus: 'DEACTIVATED');

    $contexts = app(RoleAccountResolver::class)
        ->switchableOptions($donor)
        ->map(fn ($option) => $option->context);

    expect($contexts)->not->toContain(RoleContext::Donor);
});

it('logs a donor out on the next donor request once their account stops being active (R1.14)', function (): void {
    // The per-request live check, on the donor panel specifically. The switcher
    // half is covered above; this is the half where an account that goes
    // non-active mid-session must not keep serving panel requests, which is the
    // same rule R1.14 states for /admin/* and /bsf/*.
    $donor = donorWith();

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', trustDonorDevice($donor))
        ->get('/donor/home')
        ->assertOk();

    DonorAccount::query()
        ->where('user_id', $donor->id)
        ->firstOrFail()
        ->update(['active_status' => 'DEACTIVATED']);

    $this->get('/donor/home')->assertRedirect(route('filament.donor.auth.login'));

    expect(auth('donor')->check())->toBeFalse();
});

it('shares the signed-in donor to the Inertia layout so the header can offer sign out', function (): void {
    // `$request->user()` resolves the default `web` guard, so a donor was null in
    // the shared props and the public header never showed them as signed in.
    $donor = donorWith();

    $this->actingAs($donor, 'donor');

    $shared = (new HandleInertiaRequests)->share(request());

    expect($shared['auth']['user']?->getKey())->toBe($donor->getKey());
});

it('holds a self-deactivated donor on the reactivation page instead of the panel (R2.1)', function (): void {
    $donor = donorWith(activeStatus: 'DEACTIVATED');

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', trustDonorDevice($donor));

    $response = $this->get('/donor/home');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('reactivate-account');
});

it('settles on a real page from the bare panel root instead of redirecting to itself', function (): void {
    // /donor is RedirectToHomeController, and the login response sends people
    // there (Filament::getUrl() returns the panel root when no tenant applies).
    //
    // That controller resolves its target with $panel->getRedirectUrl(), which
    // deliberately ignores ->homeUrl() and instead picks the first item in the
    // sidebar navigation. The donor panel had NO navigation items at all, so
    // getRedirectUrl() fell through to url($panel->getPath()) — /donor, the very
    // route being served. The result was /donor redirecting to /donor until the
    // browser gave up: ERR_TOO_MANY_REDIRECTS, thrown by nothing in the log.
    //
    // This is donor-specific for the same reason it is a real bug: the admin and
    // facility panels both have resources, so their first navigation item is a
    // real page and the root resolves correctly.
    $donor = donorWith();

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', trustDonorDevice($donor));

    $url = '/donor';

    // Browsers give up after ~20 hops; a chain needing that many is a loop.
    for ($hop = 0; $hop < 20; $hop++) {
        $response = $this->get($url);

        if ($response->isOk()) {
            break;
        }

        $response->assertRedirect();
        $url = $response->headers->get('Location');
    }

    expect($response->isOk())->toBeTrue('The panel root never resolved to a page');
    expect($url)->not->toContain('/donor/login');
});

it('does not bounce a deactivated donor between the reactivation page and another gate', function (array $attributes, string $route): void {
    // Each donor gate exempted only its OWN page, so a donor who is both
    // self-deactivated and holding another gate was bounced off the reactivation
    // page onto that gate, which bounced them straight back — ERR_TOO_MANY_
    // REDIRECTS on a plain page load, with nothing clickable to explain it. This
    // is the state every account-link donor starts in: deactivated is their own
    // doing, but "has not accepted the Terms" is the default.
    //
    // The invariant is that the chain TERMINATES, not that every gate page opens
    // directly: reactivation deliberately outranks the other gates, so reaching
    // Terms or the profile page while deactivated still routes through
    // reactivation first. What must not happen is the two gates ping-ponging.
    $donor = donorWith($attributes, activeStatus: 'DEACTIVATED');

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', trustDonorDevice($donor));

    foreach (['/donor/home', '/donor/reactivate-account', route($route)] as $start) {
        $url = $start;
        $hops = [];

        // Browsers give up after ~20; a chain that needs that many is a loop.
        for ($hop = 0; $hop < 20; $hop++) {
            $response = $this->get($url);

            if ($response->isOk()) {
                break;
            }

            $response->assertRedirect();
            $url = $response->headers->get('Location');
            $hops[] = $url;
        }

        expect($response->isOk())->toBeTrue("{$start} never settled on a page");
        // Reactivation is the one place every path must end up, so a donor can
        // always find the button that clears it.
        expect($hops === [] || end($hops) === route('filament.donor.pages.reactivate-account'))->toBeTrue();
    }
})->with([
    'Terms gate' => [['termsconditions_consented' => false], 'filament.donor.pages.accept-terms'],
    'password gate' => [['require_pw_change' => true], 'filament.donor.auth.profile'],
]);

it('lets a deactivated donor open the reactivation page and sign out (R2.1)', function (): void {
    $donor = donorWith(activeStatus: 'DEACTIVATED');

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', trustDonorDevice($donor));

    $this->get('/donor/reactivate-account')->assertOk()->assertSee('Reactivate donor access');

    $response = $this->post('/donor/logout');
    $response->assertRedirect();
    expect($response->headers->get('Location'))->not->toContain('reactivate-account');
});

it('does not reactivate by merely signing in, only when the donor confirms (R2.1)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    (new AuditActionTypeSeeder)->run();
    $donor = donorWith(activeStatus: 'DEACTIVATED');

    $this->actingAs($donor, 'donor')->withCookie('device_id', trustDonorDevice($donor));
    $this->get('/donor/home');

    expect($donor->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated);

    Livewire\Livewire::test(ReactivateAccount::class)->call('reactivate');

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'DONOR_ACCOUNT_REACTIVATED'))->firstOrFail();

    expect($donor->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active)
        ->and($audit->actor_id)->toBe($donor->id)
        ->and(Notification::query()->count())->toBe(0);
});

it('sends nothing to a donor who is not deactivated on the reactivation page (R2.1)', function (): void {
    $donor = donorWith();

    $this->actingAs($donor, 'donor')->withCookie('device_id', trustDonorDevice($donor));

    $response = $this->get('/donor/reactivate-account');

    $response->assertRedirect();
});

it('refuses a suspended donor at sign-in so they never reach the gate (R2.1)', function (): void {
    $suspended = donorWith(activeStatus: 'SUSPENDED');
    $deactivated = donorWith(activeStatus: 'DEACTIVATED');
    $provider = Auth::guard('donor')->getProvider();
    $emailOf = fn (User $user) => $user;

    foreach ([[$suspended, false], [$deactivated, true]] as [$user, $allowed]) {
        $contact = Contact::create(['contact' => 'donor'.$user->id.'@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);

        expect($provider->retrieveByCredentials(['email' => $contact->contact]) !== null)->toBe($allowed);
    }
});

it('shows only the signed-in donors visit descriptions and excludes clinical details', function (): void {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Deferred,
        'ended_at' => now(),
        'outcome_notes' => 'private outcome sentinel',
        'blood_pressure_mmhg' => 'private vitals sentinel',
    ]);
    foreach ([DonationAction::Applied, DonationAction::PassedInterview] as $index => $action) {
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => $action,
            'details' => ['reason' => 'private clinical sentinel'],
            'recorded_by' => $attempt->created_by,
            'occured_at' => now()->addMinutes($index),
        ]);
    }
    $otherAttempt = DonationAttempt::factory()->create();
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $otherAttempt->id,
        'action' => DonationAction::DonorCancelled,
        'recorded_by' => $otherAttempt->created_by,
        'occured_at' => now(),
    ]);

    // The home top is a single callout plus aggregates now: the ended visit's
    // timeline lives in Donation history, and nothing on the page may carry
    // another donor's rows or clinical detail.
    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get(History::getUrl(panel: 'donor').'?donor_id='.$otherAttempt->donor_id)
        ->assertOk()
        ->assertDontSee('Current visit')
        ->assertDontSee('Your visit is in progress')
        ->assertSeeInOrder(['Applied', 'Passed interview'])
        ->assertDontSee('Cancelled by donor')
        ->assertDontSee('private clinical sentinel')
        ->assertDontSee('private outcome sentinel')
        ->assertDontSee('private vitals sentinel');

});

it('shows eligibility from completed donation time and current deferral without disclosing the reason', function (
    string $donatedAt,
    ?string $severity,
    ?string $until,
    string $expected,
    string $expectedAction,
): void {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    $user = donorWith();
    $donor = Donor::factory()->create([
        'profile_id' => $user->profile_id,
        'deferral_status' => $severity,
        'deferred_until' => $until,
    ]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => '2026-06-01 09:00:00',
        // One moment (R6.3): the attempt's end and its DONATED entry are written from the same value.
        'ended_at' => $donatedAt,
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'details' => ['reason' => 'private deferral sentinel'],
        'recorded_by' => $attempt->created_by,
        'occured_at' => $donatedAt,
    ]);

    $response = $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee($expected)
        ->assertSee($expectedAction)
        ->assertSee(Carbon::parse($donatedAt)->format('M j, Y'))
        ->assertDontSee('private deferral sentinel');

    if ($expectedAction !== 'View donation sites') {
        $response->assertDontSee('View donation sites');
    }

    // B110: the home says only Eligible or Not eligible; the details are on the Eligibility page.
    $response->assertSee(str_contains($expected, 'Staff will check') ? 'Eligible' : 'Not eligible');
    $response->assertSee('Eligibility details');
})->with([
    'one day before 90 days' => ['2026-07-15 10:00:00', null, null, 'Eligible again Oct 13, 2026.', 'Browse blood drives'],
    'at the 90-day date' => ['2026-07-14 10:00:00', null, null, 'Staff will check that you can donate when you arrive.', 'View donation sites'],
    'temporary extends the return date' => ['2026-07-14 10:00:00', 'TEMPORARY', '2026-11-01', 'Eligible again Nov 1, 2026.', 'Browse blood drives'],
    'expired temporary deferral' => ['2026-07-14 10:00:00', 'TEMPORARY', '2026-10-01', 'Staff will check that you can donate when you arrive.', 'View donation sites'],
    'indefinite blocks a return date' => ['2026-07-14 10:00:00', 'INDEFINITE', null, 'Deferred. See your eligibility details.', 'Eligibility details'],
    'permanent blocks a return date' => ['2026-07-14 10:00:00', 'PERMANENT', null, 'Deferred. See your eligibility details.', 'Eligibility details'],
]);

it('tells a donor past the oldest age that they can no longer donate, and offers no donation site (R4.1, B110)', function (): void {
    $user = donorWith();
    $user->profile->forceFill(['birthdate' => now()->subYears(70)->toDateString()])->save();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => now()->subYear(),
        'ended_at' => now()->subYear(),
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => now()->subYear(),
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee('Not eligible')
        ->assertSee('Donors are accepted up to 65, so you can no longer donate.')
        ->assertSee('Eligibility details')
        ->assertDontSee('View donation sites')
        ->assertDontSee('Browse blood drives');
});
it('shows the donor own QR code in the heading action without exposing another donor code', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    $other = donorWith();

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee('My QR')
        ->assertDontSee($other->donorAccount->id);

    $page = Livewire\Livewire::test(Home::class)
        ->mountAction('myQR')
        ->assertActionMounted('myQR');

    expect($page->instance()->getMountedAction()->getModalHeading())->toBe('Your donor code');

    $this->blade('{{ $schema }}', ['schema' => $page->instance()->getSchema('mountedActionSchema0')])
        ->assertSee('<svg', false)
        ->assertSee($user->name)
        // The code is shown in full, as the Overview and the app show it (owner, 2026-11-06).
        ->assertSee($user->donorAccount->id)
        ->assertDontSee($other->donorAccount->id);
});

it('paginates past visits without including the current visit', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $current = DonationAttempt::factory()->create(['donor_id' => $donor->id]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $current->id,
        'action' => DonationAction::PassedCheckup,
        'recorded_by' => $current->created_by,
        'occured_at' => now(),
    ]);
    for ($day = 1; $day <= 11; $day++) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::DonorCancelled,
            'started_at' => sprintf('2026-01-%02d 09:00:00', $day),
            'ended_at' => sprintf('2026-01-%02d 10:00:00', $day),
            'blood_bank_id' => $current->blood_bank_id,
            'created_by' => $current->created_by,
        ]);
    }
    $this->actingAs($user, 'donor');

    Livewire\Livewire::test(History::class)
        ->assertSee('Jan 11, 2026')
        ->assertDontSee('Jan 1, 2026')
        ->call('nextPage')
        ->assertSee('Jan 1, 2026')
        ->assertDontSee('Jan 11, 2026')
        ->assertDontSee('waiting for interview');
});

it('links directly to history from the donor sidebar', function (): void {
    $user = donorWith();

    $response = $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get(History::getUrl(panel: 'donor'))
        ->assertOk();

    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $links = (new DOMXPath($document))->query('//*[@id="fi-main-sidebar"]//a[@href="'.History::getUrl(panel: 'donor').'" and normalize-space(.)="History"]');

    expect($links->length)->toBe(1);
});

it('renders a generic past deferral and escapes timeline descriptions', function (): void {
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Deferred,
        'ended_at' => now(),
        'outcome_notes' => 'private deferral reason',
    ]);
    $entry = DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Deferred,
        'recorded_by' => $attempt->created_by,
        'occured_at' => now(),
        'details' => ['reason' => 'private deferral reason'],
    ]);
    $entry->forceFill(['description' => 'Deferred <script>alert("unsafe")</script>'])->save();

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get(History::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('Deferred <script>alert("unsafe")</script>')
        ->assertDontSee('<script>alert("unsafe")</script>', false)
        ->assertDontSee('private deferral reason');
});

it('redirects an anonymous visitor away from personal donation history', function (): void {
    $this->get(History::getUrl(panel: 'donor'))->assertRedirect(route('filament.donor.auth.login'));
});

/** The signed snapshot is copied from the real page, just as the browser sends it. */
function donorHistorySnapshot(string $html): string
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    foreach ($matches[1] as $encoded) {
        $snapshot = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $memo = json_decode($snapshot, true)['memo'];

        if ($memo['path'] === trim(parse_url(History::getUrl(panel: 'donor'), PHP_URL_PATH), '/') && $memo['name'] === History::class) {
            return $snapshot;
        }
    }

    throw new LogicException('The donor history did not render a signed Livewire snapshot.');
}

it('enforces the first-login gates on a real history pagination request', function (array $attributes, string $route): void {
    $user = donorWith();
    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user));
    $snapshot = donorHistorySnapshot($this->get(History::getUrl(panel: 'donor'))->assertOk()->getContent());
    $user->update($attributes);
    $this->actingAs($user->fresh(), 'donor');

    $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['method' => 'nextPage', 'params' => [], 'path' => '']],
        ]],
    ], ['X-Livewire' => 'true'])
        ->assertRedirect(route($route))
        ->assertDontSee('Your donor code');
})->with([
    'Terms gate' => [['termsconditions_consented' => false], 'filament.donor.pages.accept-terms'],
    'password gate' => [['require_pw_change' => true], 'filament.donor.auth.profile'],
]);

it('invalidates history pagination after a device loses trust', function (): void {
    $this->freezeTime();
    $user = donorWith();
    $deviceId = trustDonorDevice($user);
    $this->actingAs($user, 'donor')->withCookie('device_id', $deviceId);
    $snapshot = donorHistorySnapshot($this->get(History::getUrl(panel: 'donor'))->assertOk()->getContent());
    UserTrustedDevice::query()->where('user_id', $user->id)->delete();
    $this->travel(6)->minutes();

    $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['method' => 'nextPage', 'params' => [], 'path' => '']],
        ]],
    ], ['X-Livewire' => 'true'])
        ->assertRedirect(route('filament.donor.auth.login'))
        ->assertDontSee('Your donor code');
});

it('invalidates history pagination after donor account access is removed', function (string $status, string $route): void {
    $user = donorWith();
    $this->actingAs($user, 'donor')->withCookie('device_id', trustDonorDevice($user));
    $snapshot = donorHistorySnapshot($this->get(History::getUrl(panel: 'donor'))->assertOk()->getContent());
    $user->donorAccount()->update(['active_status' => $status]);
    $this->actingAs($user->fresh(), 'donor');

    $this->withCredentials()->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['method' => 'nextPage', 'params' => [], 'path' => '']],
        ]],
    ], ['X-Livewire' => 'true'])
        ->assertRedirect(route($route))
        ->assertDontSee('Your donor code');
})->with([
    'self-deactivation requires reactivation' => ['DEACTIVATED', 'filament.donor.pages.reactivate-account'],
    'suspension requires signing in again' => ['SUSPENDED', 'filament.donor.auth.login'],
]);

it('uses the most recent completed donation rather than an older eligible cycle', function (): void {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    foreach (['2026-06-01 10:00:00', '2026-07-15 10:00:00'] as $donatedAt) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated,
            'started_at' => $donatedAt,
            'ended_at' => $donatedAt,
        ]);
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Donated,
            'recorded_by' => $attempt->created_by,
            'occured_at' => $donatedAt,
        ]);
    }

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertSee('Eligible again Oct 13, 2026.')
        ->assertSee('Not eligible');
});

it('never exposes the collected unit or its screening outcome in donor history', function (): void {
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $unit = BloodUnit::factory()->create(['hiv_ag_ab' => true]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $unit->kept_by_verified_bsf,
        'created_by' => $unit->added_by,
        'status' => DonationAttemptStatus::Donated,
        'ended_at' => now(),
        'collected_blood_id' => $unit->serial_number,
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => now(),
    ]);
    BloodUnitTimeline::query()->create([
        'blood_id' => $unit->serial_number,
        'action' => BloodUnitAction::FailedScreening,
        'description' => 'private unit screening outcome',
        'notes' => 'private discard reason',
        'bsf_verified_id_at_time' => $unit->kept_by_verified_bsf,
        'recorded_by' => $unit->added_by,
        'occured_at' => now(),
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get(History::getUrl(panel: 'donor'))
        ->assertSee('Donated')
        ->assertDontSee($unit->serial_number)
        ->assertDontSee('private unit screening outcome')
        ->assertDontSee('private discard reason')
        ->assertDontSee('hiv_ag_ab');
});

// --- Donor home refresh ---

/** A facility plus staff able to publish requests for the home feed. */
function donorHomeRequestSupport(): object
{
    $facility = DonorHomeFixtures::facility('Ormoc Home Bank');
    $staff = DonorHomeFixtures::staff(DonorHomeFixtures::user(DonorHomeFixtures::profile()), $facility);

    return (object) ['facility' => $facility, 'staff' => $staff];
}

/** A published PENDING request with a single open slot. */
function donorHomePublishedRequest(object $support, string $bloodType = 'O', string $rh = 'POSITIVE'): BloodRequest
{
    $request = DonorHomeFixtures::request($support->facility, $support->staff, $bloodType, $rh, true);
    DonorHomeFixtures::requestUnit($request, 'WHOLE_BLOOD', 'PENDING');

    return $request;
}

it('keeps eligibility guidance in the next-step callout', function (array $donorAttributes, ?string $donatedAt, string $expected): void {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    $user = donorWith();
    Donor::factory()->create(['profile_id' => $user->profile_id, ...$donorAttributes]);

    if ($donatedAt !== null) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $user->donor()->firstOrFail()->id,
            'status' => DonationAttemptStatus::Donated,
            'started_at' => '2026-06-01 09:00:00',
            'ended_at' => $donatedAt,
        ]);
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Donated,
            'recorded_by' => $attempt->created_by,
            'occured_at' => $donatedAt,
        ]);
    }

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee($expected);
})->with([
    'first donation' => [[], null, 'First donation: screening required.'],
    'eligible' => [[], '2026-07-14 10:00:00', 'Staff will check that you can donate when you arrive.'],
    'waiting' => [[], '2026-07-15 10:00:00', 'Eligible again Oct 13, 2026.'],
    'deferred' => [['deferral_status' => 'INDEFINITE'], '2026-07-14 10:00:00', 'Deferred. See your eligibility details.'],
]);

it('shows empty home aggregates before the first completed donation', function (): void {
    $attempted = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $attempted->profile_id]);
    DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::DonorCancelled,
        'ended_at' => now(),
    ]);

    $this->actingAs($attempted, 'donor')
        ->withCookie('device_id', trustDonorDevice($attempted))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee('Donation summary')
        ->assertSee('No donations yet')
        ->assertSee('View donor overview')
        ->assertSee(Overview::getUrl(panel: 'donor'), false)
        ->assertDontSee('Total donations')
        ->assertDontSee('Last donation')
        ->assertSee('First donation: screening required.');
});

it('counts only successful donations and shows the most recent one in the home stats', function (): void {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);

    foreach (['2026-06-01 10:00:00', '2026-07-14 10:00:00'] as $donatedAt) {
        $attempt = DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated,
            'started_at' => $donatedAt,
            'ended_at' => $donatedAt,
        ]);
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => DonationAction::Donated,
            'recorded_by' => $attempt->created_by,
            'occured_at' => $donatedAt,
        ]);
    }

    // An attempt that started but never completed is not a donation.
    $cancelled = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::DonorCancelled,
        'started_at' => '2026-08-01 10:00:00',
        'ended_at' => '2026-08-01 10:30:00',
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $cancelled->id,
        'action' => DonationAction::DonorCancelled,
        'recorded_by' => $cancelled->created_by,
        'occured_at' => '2026-08-01 10:30:00',
    ]);

    $otherAttempt = DonationAttempt::factory()->create([
        'status' => DonationAttemptStatus::Donated,
        'ended_at' => '2026-09-20 10:00:00',
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $otherAttempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $otherAttempt->created_by,
        'occured_at' => '2026-09-20 10:00:00',
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSeeInOrder(['Eligible', 'Donation summary', 'Total donations', 'First donation', 'Jun 1, 2026', 'Last donation', 'Jul 14, 2026', 'Open blood requests'])
        ->assertSeeTextInOrder(['Total donations', '2', 'First donation'])
        ->assertSee('Last donation')
        ->assertSee('Jun 1, 2026')
        ->assertSee('Jul 14, 2026')
        ->assertDontSee('Sep 20, 2026')
        ->assertDontSee('No donations yet');
});

it('leaves the next-donation line to the overview and links the home summary to it (B110)', function (): void {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => '2026-07-20 10:00:00',
        'ended_at' => '2026-07-20 10:00:00',
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'recorded_by' => $attempt->created_by,
        'occured_at' => '2026-07-20 10:00:00',
    ]);
    $this->actingAs($user, 'donor');

    Livewire\Livewire::test(DonorHomeStats::class)
        ->assertSee('fi-compact', false)
        ->assertSee('Donation summary')
        ->assertDontSee('Next donation')
        ->assertSee('View donor overview')
        ->assertSee(Overview::getUrl(panel: 'donor'), false)
        ->assertSee('aria-label="View donor overview"', false);
});

it('paginates open request rows forward and back using Livewire state', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    Donor::factory()->create(['profile_id' => $user->profile_id, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE']);
    $support = donorHomeRequestSupport();
    $requests = collect();

    for ($day = 1; $day <= 11; $day++) {
        $request = donorHomePublishedRequest($support);
        $request->update(['requested_at' => sprintf('2026-01-%02d 09:00:00', $day)]);
        $requests->push($request);
    }

    $this->actingAs($user, 'donor');
    $firstUrl = OpenRequestResource::getUrl('view', ['record' => $requests->first()], panel: 'donor');
    $lastUrl = OpenRequestResource::getUrl('view', ['record' => $requests->last()], panel: 'donor');

    Livewire\Livewire::test(ListOpenRequests::class)
        ->assertSee($firstUrl)
        ->assertDontSee($lastUrl)
        ->call('nextPage', 'page')
        ->assertSee($lastUrl)
        ->assertDontSee($firstUrl)
        ->call('previousPage', 'page')
        ->assertSee($firstUrl)
        ->assertDontSee($lastUrl);

    Livewire\Livewire::withQueryParams(['page' => 2])
        ->test(ListOpenRequests::class)
        ->assertSee($lastUrl)
        ->assertDontSee($firstUrl);
});

it('lists an emergency before older ordinary requests, on the list and the home feed (B61)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    Donor::factory()->create(['profile_id' => $user->profile_id, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE']);
    $support = donorHomeRequestSupport();

    $older = donorHomePublishedRequest($support);
    $older->update(['requested_at' => '2026-01-01 09:00:00']);
    $newer = donorHomePublishedRequest($support);
    $newer->update(['requested_at' => '2026-01-05 09:00:00']);
    $emergency = donorHomePublishedRequest($support);
    $emergency->update(['requested_at' => '2026-01-09 09:00:00', 'is_emergency' => true]);

    $this->actingAs($user, 'donor');

    $url = fn (BloodRequest $request): string => OpenRequestResource::getUrl('view', ['record' => $request], panel: 'donor');

    Livewire\Livewire::test(ListOpenRequests::class)
        ->assertSeeInOrder([$url($emergency), $url($older), $url($newer)]);

    expect(BloodRequest::query()->inDonorFeedFor('O', 'POSITIVE')->pluck('id')->all())
        ->toBe([$emergency->getKey(), $older->getKey(), $newer->getKey()]);
});

it('shows at most three open requests with needed-first rows on home', function (): void {
    $support = donorHomeRequestSupport();

    for ($i = 0; $i < 6; $i++) {
        donorHomePublishedRequest($support);
    }

    // Untyped, so every published request matches and the 3-cap binds.
    $user = donorWith();

    $content = $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee('O+')
        ->assertSee('View all requests')
        ->getContent();

    expect(substr_count($content, 'donation still needed'))->toBe(3);
});

// The home page shows four drives (two rows of two), not three: it was changed deliberately in
// "show item counts on browse buttons" and this test was left at three.
it('shows at most four upcoming drives as cards with a browse footer on home', function (): void {
    $user = donorWith();
    Donor::factory()->create(['profile_id' => $user->profile_id]);
    foreach (range(1, 5) as $index) {
        BloodDrive::factory()->create([
            'venue_name' => 'Home preview drive '.$index,
            'start' => now()->addDays($index)->startOfDay(),
            'end' => now()->addDays($index)->endOfDay(),
        ]);
    }

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee('Blood drives')
        ->assertSeeInOrder(['Home preview drive 1', 'Home preview drive 2', 'Home preview drive 3', 'Home preview drive 4'])
        ->assertDontSee('Home preview drive 5')
        ->assertSee("I'm willing")
        ->assertSee('Browse all drives');
});

it('marks and withdraws drive willingness from the home cards', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    Donor::factory()->create(['profile_id' => $user->profile_id]);
    $drive = BloodDrive::factory()->create();
    $this->actingAs($user, 'donor');

    Livewire\Livewire::test(Home::class)
        ->callAction(TestAction::make('markWilling'.$drive->getKey())->schemaComponent(schema: 'content'))
        ->assertNotified();

    expect(BloodDriveWillingDonor::query()->where('blood_drive_id', $drive->getKey())->count())->toBe(1);

    Livewire\Livewire::test(Home::class)
        ->callAction(TestAction::make('withdrawWilling'.$drive->getKey())->schemaComponent(schema: 'content'))
        ->assertNotified();

    expect(BloodDriveWillingDonor::query()->where('blood_drive_id', $drive->getKey())->count())->toBe(0);
});

it('opens only the signed-in donors recorded visit updates in the home modal', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'outcome_notes' => 'private visit outcome',
        'blood_pressure_mmhg' => 'private visit vitals',
    ]);

    foreach ([DonationAction::Applied, DonationAction::PassedInterview] as $index => $action) {
        DonationAttemptTimeline::query()->create([
            'donation_attempt_id' => $attempt->id,
            'action' => $action,
            'details' => ['reason' => 'private visit detail'],
            'recorded_by' => $attempt->created_by,
            'occured_at' => Carbon::parse('2026-10-12 09:00:00')->addMinutes($index),
        ]);
    }

    $otherAttempt = DonationAttempt::factory()->create();
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $otherAttempt->id,
        'action' => DonationAction::DonorCancelled,
        'recorded_by' => $otherAttempt->created_by,
        'occured_at' => '2026-10-12 09:02:00',
    ]);
    $this->actingAs($user, 'donor');

    Livewire\Livewire::test(Home::class)
        ->assertDontSee('Passed interview')
        ->mountAction(TestAction::make('viewVisitUpdates')->schemaComponent(schema: 'content'))
        ->assertActionMounted(TestAction::make('viewVisitUpdates')->schemaComponent(schema: 'content'))
        ->assertSeeInOrder(['Applied', 'Oct 12, 2026 9:00 AM', 'Passed interview', 'Oct 12, 2026 9:01 AM'])
        ->assertDontSee('Cancelled by donor')
        ->assertDontSee('private visit detail')
        ->assertDontSee('private visit outcome')
        ->assertDontSee('private visit vitals');
});

it('shows an empty visit timeline without another donors updates', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    $otherAttempt = DonationAttempt::factory()->create();
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $otherAttempt->id,
        'action' => DonationAction::PassedInterview,
        'recorded_by' => $otherAttempt->created_by,
        'occured_at' => now(),
    ]);
    $this->actingAs($user, 'donor');

    Livewire\Livewire::test(DonorVisitUpdates::class)
        ->assertSee('No updates yet. Staff record each step here.')
        ->assertDontSee('Passed interview');
});

it('keeps the checked-in callout after dismiss while a visit is open', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    DonationAttempt::factory()->create(['donor_id' => $donor->id]);
    $this->actingAs($user, 'donor');

    Livewire\Livewire::test(Home::class)
        ->assertSee('View visit updates')
        ->call('dismissCallout')
        ->assertSee('View visit updates');
});

it('dismisses the home callout for the current view only', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = donorWith();
    $this->actingAs($user, 'donor');

    Livewire\Livewire::test(Home::class)
        ->assertSee('View donation sites')
        ->call('dismissCallout')
        ->assertDontSee('View donation sites');

    // A fresh view resets: the dismissal is Livewire state, never stored.
    Livewire\Livewire::test(Home::class)->assertSee('View donation sites');
});

it('links home request rows to the donor view instead of the public page', function (): void {
    $support = donorHomeRequestSupport();
    $request = donorHomePublishedRequest($support);

    $user = donorWith();

    $content = $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee('View all requests')
        ->assertSee('1 donation still needed')
        ->getContent();

    expect($content)->toContain('/donor/open-requests/'.$request->getKey())
        ->and($content)->not->toContain('/requests/'.$request->getKey());
});

it('shows the donor view with aggregate progress and no patient detail', function (): void {
    $support = donorHomeRequestSupport();
    $request = donorHomePublishedRequest($support);
    $request->update(['patient_name' => 'PrivateRequestedPatientSentinel']);

    $user = donorWith();

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/open-requests/'.$request->getKey())
        ->assertOk()
        ->assertSee('O+ requested')
        ->assertSee('Pending')
        ->assertSee('1 donation still needed')
        ->assertDontSee($request->patient_name);
});

it('titles an in-progress visit by its stage with supporting copy', function (): void {
    $user = donorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::WaitingPhlebotomy,
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee('checked in: waiting for blood collection')
        ->assertSee('Tell staff if you feel uncomfortable')
        ->assertSee('View visit updates')
        ->assertDontSee('Show donor code')
        ->assertDontSee('visit in progress');
});

it('tells a temporarily deferred donor they are not eligible until their return date (B110)', function (): void {
    $this->travelTo(now()->setDate(2026, 10, 12)->startOfDay());
    $user = donorWith();
    Donor::factory()->create([
        'profile_id' => $user->profile_id,
        'deferral_status' => 'TEMPORARY',
        'deferred_until' => '2026-11-01',
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', trustDonorDevice($user))
        ->get('/donor/home')
        ->assertOk()
        ->assertSee('Not eligible')
        ->assertSee('Eligible again Nov 1, 2026.')
        ->assertSee('Eligibility details');
});
