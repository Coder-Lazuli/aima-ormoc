<?php

use App\Filament\Pages\Auth\AccountSettings;
use App\Models\Audit;
use App\Models\Contact;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});
function trustedDevicesMakeUser(): User
{
    return User::factory()->create(['password' => bcrypt('password'), 'status' => 'UNVERIFIED']);
}

function trustedDevicesMakeContact(User $user, string $value = 'mine@example.com'): Contact
{
    return Contact::create([
        'contact' => $value,
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'created_at' => now(),
    ]);
}

function trustedDevicesMakeDevice(User $user, string $label, ?string $deviceId = null): UserTrustedDevice
{
    return UserTrustedDevice::create([
        'user_id' => $user->id,
        'device_id' => $deviceId ?? (string) Str::uuid(),
        'platform' => 'WEB',
        'label' => $label,
        'trusted_at' => now(),
        'last_logged_in_at' => now(),
    ]);
}

it('lists every trusted device of the signed-in user by its label', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = trustedDevicesMakeUser();
    trustedDevicesMakeDevice($user, 'Chrome on Windows');
    trustedDevicesMakeDevice($user, 'iPhone 14');
    trustedDevicesMakeDevice(trustedDevicesMakeUser(), 'Firefox on Linux');

    Auth::login($user);

    Livewire::test(AccountSettings::class)
        ->assertOk()
        ->assertSee('Trusted devices')
        ->assertSee('Chrome on Windows')
        ->assertSee('iPhone 14')
        ->assertDontSee('Firefox on Linux');
});

it('revokes a device from the account settings page and drops its row', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = trustedDevicesMakeUser();
    $device = trustedDevicesMakeDevice($user, 'Chrome on Windows');
    trustedDevicesMakeDevice($user, 'iPhone 14');

    Auth::login($user);

    Livewire::test(AccountSettings::class)
        ->callAction("revoke-device-{$device->id}")
        ->assertHasNoActionErrors()
        ->assertDontSee('Chrome on Windows')
        ->assertSee('iPhone 14');

    expect(UserTrustedDevice::query()->whereKey($device->getKey())->exists())->toBeFalse();

    $audit = Audit::query()
        ->whereHas('action', fn ($query) => $query->where('code', 'DEVICE_REVOKED'))
        ->firstOrFail();

    expect($audit->actor_id)->toBe($user->id)
        ->and($audit->subject_id)->toBe($user->id)
        ->and($audit->details['device_id'])->toBe($device->device_id);
});

it('mounts the revoke action through the schema context the rendered button uses', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = trustedDevicesMakeUser();
    $device = trustedDevicesMakeDevice($user, 'Chrome on Windows');

    Auth::login($user);

    $component = Livewire::test(AccountSettings::class);

    // The button carries a schema-component context; mounting with that context
    // (rather than only the cached-action shortcut callAction() uses) is what a
    // real click does, so a broken UI path cannot hide behind the shortcut.
    $component
        ->assertSee("mountAction('revoke-device-{$device->id}'", escape: false)
        ->assertSee('schemaComponent', escape: false);

    $component
        ->call('mountAction', "revoke-device-{$device->id}", [], ['schemaComponent' => 'content'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(UserTrustedDevice::query()->whereKey($device->getKey())->exists())->toBeFalse();
});

it('shows the empty state when no device is trusted', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = trustedDevicesMakeUser();
    trustedDevicesMakeContact($user);

    Auth::login($user);

    Livewire::test(AccountSettings::class)
        ->assertOk()
        ->assertSee('No trusted devices on file.');
});

it('disables revoking the device in use, with a reason, and offers it for the others (R1.13, B92)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = trustedDevicesMakeUser();
    $current = trustedDevicesMakeDevice($user, 'Chrome on Windows', 'device-in-use');
    $other = trustedDevicesMakeDevice($user, 'iPhone 14');

    Auth::login($user);

    Livewire::withCookies(['device_id' => 'device-in-use'])
        ->test(AccountSettings::class)
        ->assertActionEnabled("revoke-device-{$other->id}")
        ->assertActionDisabledWithReason("revoke-device-{$current->id}");
});
