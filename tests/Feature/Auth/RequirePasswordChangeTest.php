<?php

use App\Filament\Facility\Pages\Auth\AccountSettings as FacilityAccountSettings;
use App\Filament\Pages\Auth\AccountSettings;
use App\Mail\NotificationContactMail;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    Cache::flush();

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});
function makePwChangeAdmin(string $email = 'admin@example.com', bool $requireChange = false): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'require_pw_change' => $requireChange,
        'termsconditions_consented' => true,
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
    ]);

    // Without an app_admin_accounts row the admin panel refuses this user at
    // canAccessPanel, so the request never reaches the middleware under test.
    AppAdminAccount::create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'suspended' => false,
        'created_by' => null,
        'updated_by' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function makePwChangeStaff(bool $requireChange = false): User
{
    $tenant = BsfVerified::factory()->create([
        'kind' => 'BLOOD_BANK',
        'status' => 'ACTIVE',
        'display_name' => 'Ormoc Blood Bank',
    ]);

    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'require_pw_change' => $requireChange,
        'termsconditions_consented' => true,
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
    ]);

    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $tenant->id,
        'role' => 'ADMINISTRATOR',
        'suspended' => false,
        'created_by' => $user->id,
        'created_at' => now(),
        'updated_by' => $user->id,
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function trustPwChangeDevice(User $user): string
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

function pwChangeForm(): array
{
    return [
        'currentPassword' => 'password',
        'password' => 'new-password-123',
        'passwordConfirmation' => 'new-password-123',
    ];
}

// --- R1.8 login redirect ---

it('redirects to the admin profile page after login when require_pw_change is true', function (): void {
    $admin = makePwChangeAdmin(requireChange: true);

    Auth::login($admin);

    $this->withCookie('device_id', trustPwChangeDevice($admin))
        ->get('/dashboard')
        ->assertRedirect(url('/admin/profile'));
});

it('redirects to the dashboard after login when require_pw_change is false', function (): void {
    $admin = makePwChangeAdmin(requireChange: false);

    Auth::login($admin);

    $this->withCookie('device_id', trustPwChangeDevice($admin))
        ->get('/dashboard')
        ->assertOk();
});

// --- R1.8 middleware (belt and suspenders) ---

it('redirects an authenticated user with require_pw_change to the profile via middleware', function (): void {
    $admin = makePwChangeAdmin(requireChange: true);
    $deviceId = trustPwChangeDevice($admin);

    Auth::login($admin);

    $this->withCookie('device_id', $deviceId)
        ->get('/dashboard')
        ->assertRedirect(url('/admin/profile'));
});

it('does not redirect when the user is already on the panel profile page', function (): void {
    $admin = makePwChangeAdmin(requireChange: true);
    $deviceId = trustPwChangeDevice($admin);

    Auth::login($admin);

    $this->withCookie('device_id', $deviceId)
        ->get('/admin/profile')
        ->assertOk();
});

it('passes unauthenticated requests through without redirect to the profile page', function (): void {
    $response = $this->get('/dashboard');

    $redirectUrl = $response->headers->get('Location', '');
    expect($redirectUrl)->not->toContain('/profile');
});

// --- R1.8 save path ---

it('clears require_pw_change, hashes the new password, and audits a forced change without a notice (R1.8)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makePwChangeAdmin(requireChange: true);

    Auth::login($admin);

    Livewire::test(AccountSettings::class)
        ->set('data', pwChangeForm())
        ->call('save')
        ->assertHasNoErrors();

    $admin->refresh();

    expect($admin->require_pw_change)->toBeFalse()
        ->and(Hash::check('new-password-123', $admin->password))->toBeTrue()
        ->and(Notification::query()->count())->toBe(0);

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'PASSWORD_CHANGED'))
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($audit->subject_type)->toBe('users')
        ->and($audit->subject_id)->toBe($admin->id)
        ->and($audit->details['trigger'])->toBe('forced_first_login');
});

it('delivers a voluntary password change notice to the verified contact channel (R1.8)', function (): void {
    Mail::fake();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makePwChangeAdmin(requireChange: false);

    // `notify` is deliberately not set: the delivery must not depend on any
    // caller remembering to write it, only on the consent-driven default.
    $contact = Contact::create([
        'contact' => 'forced-change@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $admin->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'created_at' => now(),
    ]);

    Auth::login($admin);

    Livewire::test(AccountSettings::class)
        ->set('data', pwChangeForm())
        ->call('save')
        ->assertHasNoErrors();

    expect($contact->fresh()->notify)->toBeTrue();

    Mail::assertSent(
        NotificationContactMail::class,
        fn (NotificationContactMail $mail): bool => $mail->hasTo($contact->contact),
    );
});

it('still delivers a voluntary password change notice when the contact has notify disabled (R6.1)', function (): void {
    Mail::fake();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makePwChangeAdmin(requireChange: false);

    $contact = Contact::create([
        'contact' => 'muted@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $admin->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'notify' => false,
        'created_at' => now(),
    ]);

    Auth::login($admin);

    Livewire::test(AccountSettings::class)
        ->set('data', pwChangeForm())
        ->call('save')
        ->assertHasNoErrors();

    // A security notice ignores the contact's switch.
    expect(Notification::query()->count())->toBe(1);

    Mail::assertSent(
        NotificationContactMail::class,
        fn (NotificationContactMail $mail): bool => $mail->hasTo($contact->contact),
    );
});

it('audits a voluntary password change, notifies the person, signs the app out and leaves require_pw_change untouched (R1.8)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makePwChangeAdmin(requireChange: false);
    $admin->createToken('donor-mobile-session');

    Auth::login($admin);

    Livewire::test(AccountSettings::class)
        ->set('data', pwChangeForm())
        ->call('save')
        ->assertHasNoErrors();

    $admin->refresh();

    expect($admin->require_pw_change)->toBeFalse()
        ->and($admin->tokens()->count())->toBe(0)
        ->and(Hash::check('new-password-123', $admin->password))->toBeTrue()
        ->and(Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'PASSWORD_CHANGED'))->sole()->details['trigger'])->toBe('voluntary')
        ->and(Notification::query()->sole()->notification)->toMatchArray(['trigger' => 'voluntary']);
});

it('requires a new password on a forced change', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = makePwChangeAdmin(requireChange: true);

    Auth::login($admin);

    Livewire::test(AccountSettings::class)
        ->set('data', ['currentPassword' => 'password'])
        ->call('save')
        ->assertHasFormErrors(['password']);

    expect($admin->fresh()->require_pw_change)->toBeTrue();
});

it('clears require_pw_change after a forced change on the facility guard', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $staff = makePwChangeStaff(requireChange: true);

    Auth::guard('facility')->login($staff);

    Livewire::test(FacilityAccountSettings::class)
        ->set('data', pwChangeForm())
        ->call('save')
        ->assertHasNoErrors();

    $staff->refresh();

    expect($staff->require_pw_change)->toBeFalse()
        ->and(Hash::check('new-password-123', $staff->password))->toBeTrue();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'PASSWORD_CHANGED'))
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->actor_id)->toBe($staff->id)
        ->and($audit->details['trigger'])->toBe('forced_first_login');
});

// --- R1.8 facility panel ---

it('redirects facility staff with require_pw_change to the tenant-less profile page', function (): void {
    $staff = makePwChangeStaff(requireChange: true);
    $deviceId = trustPwChangeDevice($staff);

    Auth::guard('facility')->login($staff);

    $tenant = BsfVerified::first();

    $this->withCookie('device_id', $deviceId)
        ->get('/facility/'.$tenant->slug)
        ->assertRedirect(url('/facility/profile'));
});

it('allows facility staff with require_pw_change to reach the tenant-less profile page', function (): void {
    $staff = makePwChangeStaff(requireChange: true);
    $deviceId = trustPwChangeDevice($staff);

    Auth::guard('facility')->login($staff);

    $this->withCookie('device_id', $deviceId)
        ->get('/facility/profile')
        ->assertOk();
});

it('allows facility staff without require_pw_change to access their dashboard', function (): void {
    $staff = makePwChangeStaff(requireChange: false);
    $deviceId = trustPwChangeDevice($staff);

    Auth::guard('facility')->login($staff);

    $tenant = BsfVerified::first();

    $this->withCookie('device_id', $deviceId)
        ->get('/facility/'.$tenant->slug)
        ->assertOk();
});
