<?php

use App\Actions\BlockProfileAction;
use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Enums\ProfileBlockStatus;
use App\Filament\Donor\Pages\AccountContacts;
use App\Filament\Facility\Pages\Auth\AccountSettings as FacilityAccountSettings;
use App\Filament\Pages\Auth\AccountSettings as AdminAccountSettings;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\User;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

beforeEach(function (): void {
    Cache::flush();

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();
});

function selfBlockAdmin(bool $suspended = false): User
{
    $user = User::factory()->create(['password' => bcrypt('password'), 'termsconditions_consented' => true, 'verified_at' => now()]);

    AppAdminAccount::create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'suspended' => $suspended,
        'created_by' => null,
        'updated_by' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function selfBlockStaff(?BsfVerified $facility = null, string $role = 'STAFF'): User
{
    $facility ??= BsfVerified::factory()->create(['kind' => 'BLOOD_BANK', 'status' => 'ACTIVE']);
    $user = User::factory()->create(['password' => bcrypt('password'), 'termsconditions_consented' => true, 'verified_at' => now()]);

    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role,
        'suspended' => false,
        'created_by' => $user->id,
        'created_at' => now(),
        'updated_by' => $user->id,
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

it('lets a person of any kind stop the use of their own data from their account settings, which suspends their access and signs them out (R2.11)', function (string $kind): void {
    [$panel, $page, $guard, $role] = [
        'donor' => ['donor', AccountContacts::class, 'donor', AccountRole::Donor],
        'staff' => ['facility', FacilityAccountSettings::class, 'facility', AccountRole::BloodBankStaff],
        'admin' => ['admin', AdminAccountSettings::class, 'web', AccountRole::AppAdministrator],
    ][$kind];

    // Another administrator is active, so the app administrator is not the last one.
    $user = match ($kind) {
        'donor' => RequestFixtures::donor('O'),
        'staff' => selfBlockStaff(),
        'admin' => tap(selfBlockAdmin(), fn () => selfBlockAdmin()),
    };

    Filament::setCurrentPanel(Filament::getPanel($panel));
    Auth::guard($guard)->login($user);

    Livewire::test($page)
        ->callAction('stop-using-my-data', ['current_password' => 'password'])
        ->assertHasNoActionErrors()
        ->assertRedirect(Filament::getPanel($panel)->getLoginUrl());

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'PROFILE_BLOCKED'))->sole();
    $user = $user->fresh();

    expect($user->profile->block_status)->toBe(ProfileBlockStatus::Blocked)
        ->and(match ($kind) {
            'donor' => $user->donorAccount->active_status === DonorAccountStatus::Suspended,
            'staff' => $user->bsfStaffAccount->suspended,
            'admin' => $user->appAdminAccount->suspended,
        })->toBeTrue()
        ->and($audit->actor_id)->toBe($user->id)
        ->and($audit->actor_role)->toBe($role)
        ->and($audit->details['self'])->toBeTrue()
        ->and(Auth::guard($guard)->check())->toBeFalse();
})->with(['donor', 'staff', 'admin']);

it('blocks nothing when the current password is wrong (R2.11)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = RequestFixtures::donor('O');
    Auth::guard('donor')->login($user);

    Livewire::test(AccountContacts::class)
        ->callAction('stop-using-my-data', ['current_password' => 'incorrect-password'])
        ->assertHasActionErrors(['current_password'])
        ->assertNoRedirect();

    expect($user->profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active)
        ->and(Audit::query()->count())->toBe(0);
});

it('ends the open donation attempt of a person who blocks themselves, even at another blood bank (R2.11, R2.2)', function (): void {
    $user = RequestFixtures::donor('O');
    $other = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank, 'status' => 'ACTIVE']);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => Donor::query()->where('profile_id', $user->profile_id)->value('id'),
        'blood_bank_id' => $other->id,
        'status' => DonationAttemptStatus::WaitingExamination,
        'ended_at' => null,
    ]);

    app(BlockProfileAction::class)->handle($user->profile, $user, 'DONOR');

    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::DonorCancelled)
        ->and($attempt->timeline()->sole()->recorded_by)->toBeNull();
});

it('refuses the last active App Administrator and a facility\'s only active administrator, and allows them once another is active (R2.11)', function (): void {
    $facility = BsfVerified::factory()->create(['kind' => 'BLOOD_BANK', 'status' => 'ACTIVE']);
    $onlyFacilityAdmin = selfBlockStaff($facility, 'ADMINISTRATOR');
    $onlyAdmin = selfBlockAdmin();

    // The facility factory may add administrators of its own; only $onlyAdmin is to be active.
    AppAdminAccount::query()->whereKeyNot($onlyAdmin->appAdminAccount->getKey())->update(['suspended' => true]);

    foreach ([$onlyAdmin, $onlyFacilityAdmin] as $user) {
        expect(fn () => app(BlockProfileAction::class)->handle($user->profile, $user, null))->toThrow(ValidationException::class, 'Another');
        expect($user->profile->fresh()->block_status)->toBe(ProfileBlockStatus::Active);
    }

    selfBlockAdmin();
    selfBlockStaff($facility, 'ADMINISTRATOR');

    foreach ([$onlyAdmin, $onlyFacilityAdmin] as $user) {
        app(BlockProfileAction::class)->handle($user->profile, $user, null);

        expect($user->profile->fresh()->block_status)->toBe(ProfileBlockStatus::Blocked);
    }
});
