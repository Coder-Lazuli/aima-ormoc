<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Facility\Pages\Auth\Login as FacilityLogin;
use App\Jobs\DeliverNotificationContact;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Remember me (docs/implementation-notes.md D.3): Laravel's standard remember
 * cookie may re-authenticate a request without a new login, so R1.6's
 * continuous device-trust middleware must still apply to it.
 */

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    Cache::flush();

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    Filament::setCurrentPanel(Filament::getPanel('facility'));
});

function rememberStaff(): array
{
    $tenant = BsfVerified::factory()->create([
        'kind' => BsfKind::BloodBank->value,
        'status' => BsfStatus::Active->value,
        'display_name' => 'Ormoc Blood Bank',
    ])->fresh();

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
        'role' => 'STAFF',
        'suspended' => false,
        'created_by' => $user->id,
        'created_at' => now(),
        'updated_by' => $user->id,
        'updated_at' => now(),
    ]);

    Contact::create([
        'contact' => 'remember@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);

    return [$user->fresh(), $tenant];
}

function rememberTrustedSignIn(User $user, string $deviceId, bool $remember): void
{
    UserTrustedDevice::create([
        'user_id' => $user->id,
        'device_id' => $deviceId,
        'platform' => 'WEB',
        'label' => 'Chrome on Windows',
        'trusted_at' => now(),
        'last_logged_in_at' => now(),
    ]);

    Livewire::test(FacilityLogin::class)
        ->set('loginChallengeDeviceId', $deviceId)
        ->set('data.email', 'remember@example.com')
        ->set('data.password', 'password')
        ->set('data.remember', $remember)
        ->call('authenticate');
}

function rememberRecaller(User $user): string
{
    // The exact value Laravel queued at sign-in, so the tests do not depend on its format.
    return (string) Cookie::queued(Auth::guard('facility')->getRecallerName())?->getValue();
}

function rememberForgetSession(): void
{
    // Leave the remember cookie as the only credential the next request has.
    Auth::guard('facility')->forgetUser();
    session()->flush();
}

it('stores a remember token and queues the remember cookie when "Remember me" is ticked', function (): void {
    [$user] = rememberStaff();

    rememberTrustedSignIn($user, (string) Str::uuid(), remember: true);

    expect(Auth::guard('facility')->check())->toBeTrue()
        ->and($user->fresh()->remember_token)->not->toBeEmpty()
        ->and(Cookie::queued(Auth::guard('facility')->getRecallerName()))->not->toBeNull();
});

it('stores no remember token and queues no remember cookie when "Remember me" is not ticked', function (): void {
    [$user] = rememberStaff();

    rememberTrustedSignIn($user, (string) Str::uuid(), remember: false);

    expect(Auth::guard('facility')->check())->toBeTrue()
        ->and($user->fresh()->remember_token)->toBeEmpty()
        ->and(Cookie::queued(Auth::guard('facility')->getRecallerName()))->toBeNull();
});

it('re-authenticates a request from the remember cookie alone when the device is trusted (D.3)', function (): void {
    [$user, $tenant] = rememberStaff();
    $deviceId = (string) Str::uuid();
    rememberTrustedSignIn($user, $deviceId, remember: true);

    $recaller = rememberRecaller($user);
    rememberForgetSession();

    $this->withCookie(Auth::guard('facility')->getRecallerName(), $recaller)
        ->withCookie('device_id', $deviceId)
        ->get('/facility/'.$tenant->slug)
        ->assertOk();

    expect(Auth::guard('facility')->check())->toBeTrue();
});

it('blocks a valid remember cookie replayed from an untrusted device (R1.6, D.3)', function (): void {
    [$user, $tenant] = rememberStaff();
    rememberTrustedSignIn($user, (string) Str::uuid(), remember: true);

    $recaller = rememberRecaller($user);
    rememberForgetSession();

    $this->withCookie(Auth::guard('facility')->getRecallerName(), $recaller)
        ->withCookie('device_id', (string) Str::uuid())
        ->get('/facility/'.$tenant->slug)
        ->assertRedirect(url('/facility/login'));

    expect(Auth::guard('facility')->check())->toBeFalse();
});

it('blocks a valid remember cookie that carries no device cookie (R1.6, D.3)', function (): void {
    [$user, $tenant] = rememberStaff();
    rememberTrustedSignIn($user, (string) Str::uuid(), remember: true);

    $recaller = rememberRecaller($user);
    rememberForgetSession();

    $this->withCookie(Auth::guard('facility')->getRecallerName(), $recaller)
        ->get('/facility/'.$tenant->slug)
        ->assertRedirect(url('/facility/login'));

    expect(Auth::guard('facility')->check())->toBeFalse();
});

it('rotates the remember token when the middleware signs the user out, so the replayed cookie is dead', function (): void {
    [$user, $tenant] = rememberStaff();
    rememberTrustedSignIn($user, (string) Str::uuid(), remember: true);

    $recaller = rememberRecaller($user);
    $before = $user->fresh()->remember_token;
    rememberForgetSession();

    $this->withCookie(Auth::guard('facility')->getRecallerName(), $recaller)
        ->withCookie('device_id', (string) Str::uuid())
        ->get('/facility/'.$tenant->slug);

    expect($user->fresh()->remember_token)->not->toBe($before);
});
