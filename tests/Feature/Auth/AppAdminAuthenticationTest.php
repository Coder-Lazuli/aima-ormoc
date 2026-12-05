<?php

use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

it('renders the app admin login page', function () {
    $this->get('/admin/login')->assertOk();
});

it('authenticates an active app admin using an email contact', function () {
    $user = User::factory()->withAppAdmin()->create();
    Contact::create([
        'contact' => 'admin@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
    ]);

    $provider = app('auth')->createUserProvider('app-admins');
    $authenticatedUser = $provider->retrieveByCredentials([
        'email' => 'admin@example.com',
    ]);

    expect($authenticatedUser)->toBeInstanceOf(User::class)
        ->and($provider->validateCredentials($authenticatedUser, ['password' => 'password']))->toBeTrue();
});

it('rejects suspended app admins', function () {
    $user = User::factory()->withAppAdmin()->create();
    Contact::create([
        'contact' => 'admin@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'created_at' => now(),
    ]);
    $user->appAdminAccount->update(['suspended' => true]);
    $user->unsetRelation('appAdminAccount');

    $provider = app('auth')->createUserProvider('app-admins');

    expect($provider->retrieveByCredentials(['email' => 'admin@example.com']))->toBeNull()
        ->and($provider->retrieveById($user->id))->toBeInstanceOf(User::class);
});

it('rejects bsf staff members from the admin panel when they hold no app admin account', function () {
    $verified = BsfVerified::factory()->create([
        'kind' => 'BLOOD_BANK',
        'status' => 'ACTIVE',
        'display_name' => 'Ormoc Blood Bank',
        'latitude' => 11.0042,
        'longitude' => 124.6113,
        'complete_address' => 'San Pablo Street, Ormoc City, Leyte',
        'work_days_and_hrs' => [],
    ]);

    $staff = User::factory()->create([
        'password' => Hash::make('password'),
        'status' => 'UNVERIFIED',
    ]);
    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $staff->id,
        'bsf_verified_id' => $verified->id,
        'role' => 'ADMINISTRATOR',
        'suspended' => false,
        'created_by' => $staff->id,
        'updated_by' => $staff->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($staff->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
});
