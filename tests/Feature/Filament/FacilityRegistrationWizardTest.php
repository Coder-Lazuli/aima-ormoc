<?php

use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Facility\Pages\RegisterAccount;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Profile;
use App\Models\User;
use App\Services\AccountLinks\AccountLinkSender;
use App\Support\BarangayReference;
use Carbon\CarbonInterface;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * R1.16 on the facility panel: a facility administrator gets the same wizard as an
 * app admin, limited to their own facility; plain staff get a shorter one that
 * only gives Donor access to an existing donor.
 */
beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $this->facility = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value, 'display_name' => 'Facility One'])->fresh();
    $this->other = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value, 'display_name' => 'Facility Two'])->fresh();

    $this->sent = new class implements AccountLinkSender
    {
        public array $links = [];

        public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
        {
            $this->links[] = ['contact' => $contact->contact];
        }
    };
    app()->instance(AccountLinkSender::class, $this->sent);
});

function facStaff(BsfVerified $facility, BsfStaffRole $role): User
{
    $user = User::factory()->create(['password' => bcrypt('password')]);

    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role->value,
        'suspended' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function facSignIn(User $user, BsfVerified $facility): void
{
    Auth::guard('facility')->login($user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($facility);
}

function facDonor(string $first = 'Dina'): Profile
{
    $profile = Profile::factory()->create(['first_name' => $first, 'last_name' => 'Reyes', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1992-03-03']);
    Donor::factory()->create(['profile_id' => $profile->id]);

    return $profile;
}

it('gives a facility administrator the same four-step wizard as an app admin (R1.16)', function (): void {
    facSignIn(facStaff($this->facility, BsfStaffRole::Administrator), $this->facility);

    $page = Livewire::test(RegisterAccount::class)->assertSuccessful();

    expect($page->instance()->donorOnly())->toBeFalse();
    $page->assertSee('Access')->assertSee('Review');
});

it('gives plain staff the shorter donor-only wizard, with no Access step (R1.16)', function (): void {
    facSignIn(facStaff($this->facility, BsfStaffRole::Staff), $this->facility);

    $page = Livewire::test(RegisterAccount::class)->assertSuccessful();

    expect($page->instance()->donorOnly())->toBeTrue();
    $page->assertDontSee('Grant access')->assertDontSee('Fill in the identity details');
});

it('lets a facility administrator register a new person as a BSF administrator of their own facility (R1.16, R3.3)', function (): void {
    $admin = facStaff($this->facility, BsfStaffRole::Administrator);
    facSignIn($admin, $this->facility);

    Livewire::test(RegisterAccount::class)
        ->set('data', [
            'last_name' => 'Villanueva', 'first_name' => 'Marco', 'middle_name' => '', 'suffix' => null,
            'sex' => 'MALE', 'birthdate' => '1990-01-01',
            'location' => ['province' => 'Leyte', 'city' => 'Ormoc City', 'barangay' => BarangayReference::barangays('Leyte', 'Ormoc City')[0]],
            'contact' => 'marco.v@example.com',
            'access' => ['bsf_staff' => true],
            'bsf_verified_id' => $this->facility->id,
            'bsf_role' => BsfStaffRole::Administrator->value,
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    $user = Contact::query()->where('contact', 'marco.v@example.com')->firstOrFail()->user;

    expect($user->bsfStaffAccount->role)->toBe(BsfStaffRole::Administrator->value)
        ->and((int) $user->bsfStaffAccount->bsf_verified_id)->toBe((int) $this->facility->id)
        ->and($this->sent->links)->toHaveCount(1);
});

it('does not let a facility administrator grant access for another facility or as App Administrator (R3.3)', function (): void {
    facSignIn(facStaff($this->facility, BsfStaffRole::Administrator), $this->facility);

    $data = [
        'last_name' => 'Cruz', 'first_name' => 'Ana', 'middle_name' => '', 'suffix' => null,
        'sex' => 'FEMALE', 'birthdate' => '1990-01-01',
        'location' => ['province' => 'Leyte', 'city' => 'Ormoc City', 'barangay' => BarangayReference::barangays('Leyte', 'Ormoc City')[0]],
        'contact' => 'ana.c@example.com',
    ];

    Livewire::test(RegisterAccount::class)
        ->set('data', [...$data, 'access' => ['bsf_staff' => true], 'bsf_verified_id' => $this->other->id, 'bsf_role' => 'STAFF'])
        ->call('submit')
        ->assertHasErrors();

    Livewire::test(RegisterAccount::class)
        ->set('data', [...$data, 'access' => ['app_admin' => true]])
        ->call('submit')
        ->assertHasErrors();

    expect(Contact::query()->where('contact', 'ana.c@example.com')->exists())->toBeFalse();
});

it('lets plain staff register an existing donor, giving Donor access and sending the link (R1.16, R1.17)', function (): void {
    facSignIn(facStaff($this->facility, BsfStaffRole::Staff), $this->facility);
    $donor = facDonor();

    Livewire::test(RegisterAccount::class)
        ->set('data', ['profile_id' => $donor->id, 'contact' => 'dina.reyes@example.com'])
        ->call('submit')
        ->assertHasNoFormErrors();

    $user = $donor->users()->firstOrFail();

    expect($user->activation_pending)->toBeTrue()
        ->and(DonorAccount::query()->where('user_id', $user->id)->exists())->toBeTrue()
        ->and($user->bsfStaffAccount)->toBeNull()
        ->and($user->appAdminAccount)->toBeNull()
        ->and($this->sent->links)->toHaveCount(1);
});

it('does not let plain staff register someone without choosing an existing donor (R1.16)', function (): void {
    facSignIn(facStaff($this->facility, BsfStaffRole::Staff), $this->facility);

    Livewire::test(RegisterAccount::class)
        ->set('data', ['contact' => 'nobody@example.com', 'last_name' => 'Nobody', 'first_name' => 'New', 'sex' => 'MALE', 'birthdate' => '1990-01-01'])
        ->call('submit')
        ->assertHasErrors(['data.profile_id']);

    expect(Contact::query()->where('contact', 'nobody@example.com')->exists())->toBeFalse()
        ->and(Profile::query()->where('last_name', 'Nobody')->exists())->toBeFalse();
});

it('does not give plain staff a way to grant access beyond Donor (R1.16)', function (): void {
    facSignIn(facStaff($this->facility, BsfStaffRole::Staff), $this->facility);
    $donor = facDonor('Edna');

    Livewire::test(RegisterAccount::class)
        ->set('data', [
            'profile_id' => $donor->id, 'contact' => 'edna.reyes@example.com',
            'access' => ['app_admin' => true], 'bsf_verified_id' => $this->facility->id, 'bsf_role' => 'ADMINISTRATOR',
        ])
        ->call('submit');

    $user = $donor->users()->firstOrFail();

    expect($user->appAdminAccount)->toBeNull()
        ->and($user->bsfStaffAccount)->toBeNull()
        ->and(DonorAccount::query()->where('user_id', $user->id)->exists())->toBeTrue();
});

it('sends plain staff back to step 1 when the picked person has no donor record (R1.16)', function (): void {
    facSignIn(facStaff($this->facility, BsfStaffRole::Staff), $this->facility);
    $person = Profile::factory()->create(['first_name' => 'No', 'last_name' => 'Record']);

    Livewire::test(RegisterAccount::class)
        ->set('data.profile_id', $person->id)
        ->call('checkPickedProfile')
        ->assertHasErrors(['data.profile_id'])
        ->assertDispatched('wizard-profile-rejected');
});

function facStation(): BsfVerified
{
    return BsfVerified::factory()->create(['kind' => BsfKind::BloodStation->value, 'status' => BsfStatus::Active->value, 'display_name' => 'Station One'])->fresh();
}

function facFormComponent($page, string $name)
{
    return collect($page->instance()->form->getFlatComponents(withHidden: true))
        ->first(fn ($component): bool => method_exists($component, 'getName') && $component->getName() === $name);
}

function facDonorIdentity(Profile $profile, array $overrides = []): array
{
    return array_merge([
        'last_name' => $profile->last_name, 'first_name' => $profile->first_name, 'middle_name' => '', 'suffix' => null,
        'sex' => 'FEMALE', 'birthdate' => '1992-03-03',
        'contact' => 'station.hire@example.com',
        'access' => ['bsf_staff' => true],
        'bsf_role' => BsfStaffRole::Staff->value,
    ], $overrides);
}

it('gives a blood station administrator the wizard without Donor access or a profile search (R1.16, R4.4)', function (): void {
    $station = facStation();
    facSignIn(facStaff($station, BsfStaffRole::Administrator), $station);

    $page = Livewire::test(RegisterAccount::class)->assertSuccessful();

    expect($page->instance()->donorOnly())->toBeFalse()
        ->and(facFormComponent($page, 'profile_id')->isVisible())->toBeFalse()
        ->and(facFormComponent($page, 'donor')->isVisible())->toBeFalse()
        ->and(facFormComponent($page, 'bsf_staff')->isVisible())->toBeTrue();
});

it('keeps the profile search for a blood bank administrator (R1.16)', function (): void {
    facSignIn(facStaff($this->facility, BsfStaffRole::Administrator), $this->facility);

    $page = Livewire::test(RegisterAccount::class)->assertSuccessful();

    expect(facFormComponent($page, 'profile_id')->isVisible())->toBeTrue()
        ->and(facFormComponent($page, 'donor')->isVisible())->toBeTrue();
});

it('gives blood station staff no way to register anyone (R1.16, R4.4)', function (): void {
    $station = facStation();
    facSignIn(facStaff($station, BsfStaffRole::Staff), $station);

    expect(RegisterAccount::canAccess())->toBeFalse();
});

it('carries over a donor without an account when a station administrator types their details, without saying who was matched (R1.16, R4.4)', function (): void {
    $station = facStation();
    facSignIn(facStaff($station, BsfStaffRole::Administrator), $station);
    $donor = facDonor();

    Livewire::test(RegisterAccount::class)
        ->fillForm(facDonorIdentity($donor, ['bsf_verified_id' => $station->id]))
        ->goToWizardStep(2)
        ->assertSet('data.profile_id', $donor->id)
        ->assertNotNotified();
});

it('creates staff access for that donor profile and gives no Donor access (R1.16, R4.4)', function (): void {
    $station = facStation();
    facSignIn(facStaff($station, BsfStaffRole::Administrator), $station);
    $donor = facDonor();

    Livewire::test(RegisterAccount::class)
        ->set('data', array_merge(facDonorIdentity($donor, ['bsf_verified_id' => $station->id]), ['profile_id' => $donor->id]))
        ->call('submit')
        ->assertHasNoFormErrors();

    $user = Contact::query()->where('contact', 'station.hire@example.com')->firstOrFail()->user;

    expect((int) $user->profile_id)->toBe($donor->id)
        ->and((int) $user->bsfStaffAccount->bsf_verified_id)->toBe($station->id)
        ->and($user->donorAccount()->exists())->toBeFalse();
});

it('refuses a profile a station administrator did not type, and Donor access for them (R1.16, R4.4)', function (): void {
    $station = facStation();
    facSignIn(facStaff($station, BsfStaffRole::Administrator), $station);
    $donor = facDonor();
    $someoneElse = facDonor('Maria');
    $usersBefore = User::query()->count();

    Livewire::test(RegisterAccount::class)
        ->set('data', array_merge(facDonorIdentity($donor, ['bsf_verified_id' => $station->id]), ['profile_id' => $someoneElse->id]))
        ->call('submit')
        ->assertHasErrors();

    Livewire::test(RegisterAccount::class)
        ->set('data', array_merge(facDonorIdentity($donor, ['bsf_verified_id' => $station->id, 'access' => ['donor' => true]]), ['profile_id' => $donor->id]))
        ->call('submit')
        ->assertHasErrors();

    expect(User::query()->count())->toBe($usersBefore);
});

it('refuses a station administrator typing the details of someone who already has an account (R1.16)', function (): void {
    $station = facStation();
    facSignIn(facStaff($station, BsfStaffRole::Administrator), $station);
    $existing = facStaff($this->facility, BsfStaffRole::Staff);

    Livewire::test(RegisterAccount::class)
        ->set('data', array_merge(facDonorIdentity($existing->profile, ['bsf_verified_id' => $station->id, 'sex' => $existing->profile->sex instanceof BackedEnum ? $existing->profile->sex->value : $existing->profile->sex, 'birthdate' => Carbon\Carbon::parse($existing->profile->birthdate)->toDateString()])))
        ->call('submit')
        ->assertHasErrors();
});
