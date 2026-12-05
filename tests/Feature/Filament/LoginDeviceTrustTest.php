<?php

use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Filament\Facility\Pages\Auth\Login as FacilityLogin;
use App\Filament\Pages\Auth\Login as AdminLogin;
use App\Jobs\DeliverNotificationContact;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\LoginOtpChallenge;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserTrustedDevice;
use App\Services\Device\DeviceTrustService;
use App\Services\Otp\OtpSender;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

final class LoginRecordingOtpSender implements OtpSender
{
    /**
     * @var list<array{code: string, expiresAt: DateTimeInterface}>
     */
    public array $sent = [];

    public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
    {
        $this->sent[] = ['code' => $code, 'expiresAt' => $expiresAt];
    }
}

beforeEach(function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    Cache::flush();

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->sender = new LoginRecordingOtpSender;
    app()->instance(OtpSender::class, $this->sender);
});
function loginTables(): array
{
    return [
        'notification_audience', 'notifications', 'notification_types',
        'audits', 'audit_action_types', 'app_admin_accounts', 'bsf_staff_accounts',
        'bsf_verified', 'blood_service_facilities', 'contacts', 'users',
        'user_trusted_devices', 'login_otp_challenges',
    ];
}

function loginTenant(): BsfVerified
{

    return BsfVerified::factory()->create([
        'kind' => BsfKind::BloodBank->value,
        'status' => BsfStatus::Active->value,
        'display_name' => 'Ormoc Blood Bank',
    ])->fresh();
}

function loginStaff(string $email, bool $verifiedContact = false): User
{
    $tenant = loginTenant();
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
        'contact' => $email,
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => $verifiedContact ? now() : null,
    ]);

    return $user->fresh();
}

function loginAdmin(string $email): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        'termsconditions_consented' => true,
        'require_pw_change' => false,
    ]);

    Contact::create([
        'contact' => $email,
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
        'verified_at' => now(),
    ]);

    // An app_admin_accounts row is what makes this user resolvable on the
    // `web` guard at all, and the admin panel login goes through it.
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

function loginTrustDevice(User $user, string $deviceId): void
{
    app(DeviceTrustService::class)->trust($user, $deviceId);
}

function loginQueuedDeviceId(): string
{
    $cookie = Cookie::queued('device_id');

    return (string) ($cookie?->getValue() ?? '');
}

// --- Facility login flow (R1.6) ---

it('rejects incorrect credentials before starting a device challenge', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    loginStaff('staff@example.com', verifiedContact: true);

    Livewire::test(FacilityLogin::class)
        ->set('data.email', 'staff@example.com')
        ->set('data.password', 'incorrect-password')
        ->call('authenticate')
        ->assertHasFormErrors();

    expect(Auth::guard('facility')->check())->toBeFalse()
        ->and(LoginOtpChallenge::query()->count())->toBe(0);
});

it('presents an OTP challenge for a new device and completes sign-in only after a valid code', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $staff = loginStaff('staff@example.com', verifiedContact: true);

    $component = Livewire::test(FacilityLogin::class)
        ->set('data.email', 'staff@example.com')
        ->set('data.password', 'password')
        ->call('authenticate');

    expect(Auth::guard('facility')->check())->toBeFalse()
        ->and(LoginOtpChallenge::count())->toBe(1)
        ->and($this->sender->sent)->toHaveCount(1)
        ->and(loginQueuedDeviceId())->not->toBeEmpty();

    $deviceId = loginQueuedDeviceId();

    $component
        ->set('data.otpChallenge.otp', (string) $this->sender->sent[0]['code'])
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Auth::guard('facility')->check())->toBeTrue()
        ->and(Auth::guard('facility')->id())->toBe($staff->id)
        ->and(LoginOtpChallenge::first()->resolved_at)->not->toBeNull()
        ->and(UserTrustedDevice::query()->where('user_id', $staff->id)->where('device_id', $deviceId)->exists())->toBeTrue();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'DEVICE_TRUSTED'))
        ->first();

    // It is the person's first device, so there is no notice (R1.6).
    expect($audit)->not->toBeNull()
        ->and($audit->actor_id)->toBe($staff->id)
        ->and($audit->is_system)->toBeFalse()
        ->and(Notification::query()->count())->toBe(0);
});

it('signs in a trusted device with a verified contact without a challenge', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $staff = loginStaff('staff@example.com', verifiedContact: true);
    $deviceId = (string) Str::uuid();
    loginTrustDevice($staff, $deviceId);

    Livewire::test(FacilityLogin::class)
        ->set('loginChallengeDeviceId', $deviceId)
        ->set('data.email', 'staff@example.com')
        ->set('data.password', 'password')
        ->call('authenticate');

    expect(Auth::guard('facility')->check())->toBeTrue()
        ->and(Auth::guard('facility')->id())->toBe($staff->id)
        ->and(LoginOtpChallenge::count())->toBe(0);
});

it('challenges even a trusted device when the login contact is unverified and verifies it on success', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $staff = loginStaff('staff@example.com');
    $deviceId = (string) Str::uuid();
    loginTrustDevice($staff, $deviceId);
    $contact = $staff->emailContact;

    $component = Livewire::test(FacilityLogin::class)
        ->set('loginChallengeDeviceId', $deviceId)
        ->set('data.email', 'staff@example.com')
        ->set('data.password', 'password')
        ->call('authenticate');

    expect(Auth::guard('facility')->check())->toBeFalse();

    $component
        ->set('data.otpChallenge.otp', (string) $this->sender->sent[0]['code'])
        ->call('authenticate');

    expect(Auth::guard('facility')->check())->toBeTrue()
        ->and($contact->fresh()->verified_at)->not->toBeNull()
        ->and(UserTrustedDevice::query()->where('user_id', $staff->id)->where('device_id', $deviceId)->exists())->toBeTrue();
});

it('keeps the user on the challenge step when the code is incorrect', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    loginStaff('staff@example.com', verifiedContact: true);

    $component = Livewire::test(FacilityLogin::class)
        ->set('data.email', 'staff@example.com')
        ->set('data.password', 'password')
        ->call('authenticate');

    $component
        ->set('data.otpChallenge.otp', '999999')
        ->call('authenticate')
        ->assertHasErrors('data.otpChallenge.otp');

    expect(Auth::guard('facility')->check())->toBeFalse()
        ->and(LoginOtpChallenge::first()->failed_attempts)->toBe(1)
        ->and(LoginOtpChallenge::first()->resolved_at)->toBeNull();
});

it('resends the code once the previous one has expired', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    loginStaff('staff@example.com', verifiedContact: true);

    $component = Livewire::test(FacilityLogin::class)
        ->set('data.email', 'staff@example.com')
        ->set('data.password', 'password')
        ->call('authenticate');

    expect($this->sender->sent)->toHaveCount(1);

    LoginOtpChallenge::first()->forceFill(['otp_expiry' => now()->subMinute()])->save();

    $component->call('resendOtp');

    expect($this->sender->sent)->toHaveCount(2)
        ->and(LoginOtpChallenge::first()->resend_count)->toBe(1);
});

// --- Admin login flow (R1.6) ---

it('runs the same device challenge flow for the admin panel', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = loginAdmin('admin@example.com');

    $component = Livewire::test(AdminLogin::class)
        ->set('data.email', 'admin@example.com')
        ->set('data.password', 'password')
        ->call('authenticate');

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(LoginOtpChallenge::count())->toBe(1);

    $component
        ->set('data.otpChallenge.otp', (string) $this->sender->sent[0]['code'])
        ->call('authenticate');

    expect(Auth::guard('web')->check())->toBeTrue()
        ->and(Auth::guard('web')->id())->toBe($admin->id);
});
