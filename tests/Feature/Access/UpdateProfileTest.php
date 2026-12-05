<?php

use App\Actions\UpdateProfileAction;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Resources\Users\Accounts\AccountActions;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Profile;
use App\Models\User;
use App\Support\BarangayReference;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * R1.18: correcting a person's identity details.
 */
beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $this->appAdmin = User::factory()->withAppAdmin()->create();
    $this->facility = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
});

function upDonor(string $first = 'Dina'): User
{
    $profile = Profile::factory()->create(['first_name' => $first, 'last_name' => 'Reyes', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1992-03-03']);
    $user = User::factory()->create(['profile_id' => $profile->id]);
    DonorAccount::factory()->create(['user_id' => $user->id]);

    return $user->fresh();
}

function upData(Profile $profile, array $overrides = []): array
{
    return array_merge([
        'last_name' => $profile->last_name,
        'first_name' => $profile->first_name,
        'middle_name' => $profile->middle_name,
        'suffix' => $profile->suffix,
        'sex' => $profile->sex instanceof BackedEnum ? $profile->sex->value : $profile->sex,
        'birthdate' => '1992-03-03',
    ], $overrides);
}

function upPlace(int $index): array
{
    $province = 'Leyte';
    $city = 'Ormoc City';

    return ['province' => $province, 'city' => $city, 'barangay' => BarangayReference::barangays($province, $city)[$index]];
}

function upStaff(BsfVerified $facility, BsfStaffRole $role): User
{
    $user = User::factory()->create();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'bsf_verified_id' => $facility->id, 'role' => $role->value, 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);

    return $user->fresh();
}

it('corrects a typo, records each changed field and bumps the version (R1.18)', function (): void {
    $donor = upDonor('Dnia');
    $profile = $donor->profile;

    app(UpdateProfileAction::class)->handle($profile, upData($profile, ['first_name' => 'Dina']), $this->appAdmin, (int) $profile->version);

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PROFILE_UPDATED'))->firstOrFail();

    expect($profile->fresh()->first_name)->toBe('DINA')
        ->and($profile->fresh()->version)->toBe($profile->version + 1)
        // toEqual, not toBe: `details` is a MySQL JSON column decoded through
        // the 'array' cast, and MySQL does not preserve the key order a JSON
        // object was written in. The recorded change is a field => {from, to}
        // map, so key order carries no meaning and assertEquals is the honest
        // comparison - toBe fails on a correct payload whenever the driver
        // reorders.
        ->and($audit->details['changes']['first_name'])->toEqual(['from' => 'DNIA', 'to' => 'DINA'])
        ->and($audit->actor_id)->toBe($this->appAdmin->id);
});

it('writes nothing and no audit entry when nothing changed (R1.18)', function (): void {
    $profile = upDonor()->profile;

    app(UpdateProfileAction::class)->handle($profile, upData($profile), $this->appAdmin, (int) $profile->version);

    expect($profile->fresh()->version)->toBe($profile->version)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PROFILE_UPDATED'))->exists())->toBeFalse();
});

it('refuses an edit based on an out-of-date version (R1.18)', function (): void {
    $profile = upDonor()->profile;

    expect(fn () => app(UpdateProfileAction::class)->handle($profile, upData($profile, ['first_name' => 'Other']), $this->appAdmin, (int) $profile->version - 1))
        ->toThrow(ValidationException::class, 'changed by someone else');
});

it('refuses details that would duplicate another person (R1.18)', function (): void {
    $first = upDonor('Dina')->profile;
    $second = upDonor('Edna')->profile;

    expect(fn () => app(UpdateProfileAction::class)->handle($second, upData($second, ['first_name' => 'Dina']), $this->appAdmin, (int) $second->version))
        ->toThrow(ValidationException::class, 'already registered');

    expect($first->fresh()->first_name)->toBe('DINA')->and($second->fresh()->first_name)->toBe('EDNA');
});

it('refuses a non-generational suffix, and a birthdate under 16 for anyone, with an account or without (R1.18)', function (): void {
    $profile = upDonor()->profile;

    expect(fn () => app(UpdateProfileAction::class)->handle($profile, upData($profile, ['suffix' => 'MD']), $this->appAdmin, (int) $profile->version))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(UpdateProfileAction::class)->handle($profile, upData($profile, ['birthdate' => now()->subYears(10)->toDateString()]), $this->appAdmin, (int) $profile->version))
        ->toThrow(ValidationException::class, 'at least 16');
});

it('refuses a birthdate under 16 for a donor with no account too (R1.18)', function (): void {
    $profile = Profile::factory()->create(['first_name' => 'Noa', 'last_name' => 'Reyes', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1992-03-03']);
    Donor::factory()->create(['profile_id' => $profile->id]);
    $staff = upStaff($this->facility, BsfStaffRole::Staff);
    $profile = $profile->fresh();

    expect(fn () => app(UpdateProfileAction::class)->handle($profile, upData($profile, ['birthdate' => now()->subYears(15)->toDateString()]), $staff, (int) $profile->version))
        ->toThrow(ValidationException::class, 'at least 16');

    app(UpdateProfileAction::class)->handle($profile, upData($profile, ['birthdate' => now()->subYearsNoOverflow(16)->toDateString()]), $staff, (int) $profile->version);

    expect(substr((string) $profile->fresh()->birthdate, 0, 10))->toBe(now()->subYearsNoOverflow(16)->toDateString());
});

it('lets staff edit a donor-only person but not someone who holds more (R1.18)', function (): void {
    $staff = upStaff($this->facility, BsfStaffRole::Staff);
    $donor = upDonor();
    $profile = $donor->profile;

    app(UpdateProfileAction::class)->handle($profile, upData($profile, ['middle_name' => 'Cruz']), $staff, (int) $profile->version);
    expect($profile->fresh()->middle_name)->toBe('CRUZ');

    $admin = upDonor('Ana');
    AppAdminAccount::create(['user_id' => $admin->id, 'suspended' => false]);
    $adminProfile = $admin->profile;

    expect(fn () => app(UpdateProfileAction::class)->handle($adminProfile, upData($adminProfile, ['middle_name' => 'X']), $staff, (int) $adminProfile->version))
        ->toThrow(AuthorizationException::class);
});

it('offers Edit profile on the details page and saves it (R1.18)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $donor = upDonor('Dnia');

    Livewire::test(ViewAccount::class, ['record' => $donor->profile_id])
        ->assertActionVisible('editProfile')
        ->callAction('editProfile', ['last_name' => 'Reyes', 'first_name' => 'Dina', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1992-03-03', 'location' => upPlace(0), 'version' => $donor->profile->version])
        ->assertHasNoActionErrors();

    expect($donor->profile->fresh()->first_name)->toBe('DINA');
});

it('changes the address through the same province, city and barangay choice as the wizard, recorded by name (R1.18, R2.8)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $donor = upDonor();

    Livewire::test(ViewAccount::class, ['record' => $donor->profile_id])
        ->callAction('editProfile', ['last_name' => 'Reyes', 'first_name' => 'Dina', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1992-03-03', 'location' => upPlace(1), 'version' => $donor->profile->version])
        ->assertHasNoActionErrors();

    $barangay = $donor->profile->fresh()->barangay;
    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PROFILE_UPDATED'))->latest('id')->firstOrFail();

    expect($barangay->name)->toBe(upPlace(1)['barangay'])
        ->and($audit->details['changes']['address']['to'])->toContain(upPlace(1)['barangay'].', Ormoc City, Leyte');
});

it('refuses a place that is not a real province, city and barangay (R1.18)', function (): void {
    $this->actingAs($this->appAdmin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $donor = upDonor();

    Livewire::test(ViewAccount::class, ['record' => $donor->profile_id])
        ->callAction('editProfile', ['last_name' => 'Reyes', 'first_name' => 'Dina', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1992-03-03', 'location' => ['province' => 'Leyte', 'city' => 'Ormoc City', 'barangay' => 'Nowhere'], 'version' => $donor->profile->version])
        ->assertHasActionErrors(['location']);
});

it('holds the Edit profile submit while an address list is loading, as the wizard holds Next (R1.18, R1.16)', function (): void {
    $submit = AccountActions::editProfile()->getModalSubmitAction();

    expect($submit->getExtraAttributes())->toHaveKey('x-bind:disabled', '$store.location?.loading');
});
