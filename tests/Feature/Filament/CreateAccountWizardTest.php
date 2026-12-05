<?php

use App\Actions\ContactConflictResolver;
use App\Actions\RegisterAccountAction;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Enums\UserStatus;
use App\Filament\Resources\Users\Accounts\Pages\CreateAccount;
use App\Filament\Resources\Users\Accounts\Pages\ListAccounts;
use App\Models\AccountToken;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BarangayRegistered;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\User;
use App\Services\Access\GrantableAccess;
use App\Services\AccountLinks\AccountLinkSender;
use App\Services\Otp\OtpSender;
use App\Support\BarangayReference;
use App\Support\ContactNormalizer;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->admin = User::factory()->withAppAdmin()->create();

    $this->actingAs($this->admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function wizFacility(string $name, BsfStatus $status = BsfStatus::Active): BsfVerified
{
    return BsfVerified::factory()->create([
        'kind' => BsfKind::BloodBank->value,
        'status' => $status->value,
        'display_name' => $name,
    ])->fresh();
}

function wizFacilityStaffUser(BsfVerified $facility, string $role): User
{
    $user = User::factory()->create(['password' => bcrypt('password')]);

    BsfStaffAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'bsf_verified_id' => $facility->id,
        'role' => $role,
        'suspended' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

/**
 * @return array<string, mixed>
 */
/** The identity an app admin must type to register someone who has no account: they cannot browse them (R1.18). */
function wizTypedAs(Profile $profile, array $overrides = []): array
{
    return wizNewProfileData(array_merge([
        'profile_id' => $profile->id,
        'last_name' => $profile->last_name,
        'first_name' => $profile->first_name,
        'middle_name' => (string) $profile->middle_name,
        'suffix' => $profile->suffix,
        'sex' => $profile->sex instanceof BackedEnum ? $profile->sex->value : $profile->sex,
        'birthdate' => Carbon\Carbon::parse($profile->birthdate)->toDateString(),
    ], $overrides));
}

function wizNewProfileData(array $overrides = []): array
{
    return array_merge([
        'last_name' => 'Dela Cruz',
        'first_name' => 'Juana',
        'middle_name' => '',
        'suffix' => null,
        'sex' => 'FEMALE',
        'birthdate' => '1991-02-02',
        // Direct action calls take the stored id; the page resolves it from the three names below.
        'barangay_id' => BarangayReference::resolve('Leyte', 'Ormoc City', BarangayReference::barangays('Leyte', 'Ormoc City')[0])->id,
        'location' => [
            'province' => 'Leyte',
            'city' => 'Ormoc City',
            'barangay' => BarangayReference::barangays('Leyte', 'Ormoc City')[0],
        ],
        'contact' => 'juana.delacruz@example.com',
        // A brand-new person has no donor record, so donor access is not an option for them.
        'access' => ['app_admin' => true],
    ], $overrides);
}

it('shows an Add User button on the accounts page to an app admin (R1.16)', function (): void {
    Livewire::test(ListAccounts::class)
        ->assertActionVisible('addUser');
});

it('renders the wizard to an app admin and forbids it to a non-admin (R1.16)', function (): void {
    $component = Livewire::test(CreateAccount::class)->assertOk();

    expect($component->html())
        ->toContain('address-cascade grid grid-cols-1 gap-6 sm:grid-cols-2')
        ->toContain('account-review grid gap-6')
        ->not->toContain('.address-cascade {')
        ->not->toContain('.account-review {');

    $this->actingAs(User::factory()->create());

    Livewire::test(CreateAccount::class)->assertForbidden();
});

it('creates the user, claims the contact, grants every chosen access and audits each (R1.16)', function (): void {
    $facility = wizFacility('Ormoc Blood Bank');
    // Donor access needs an existing donor record.
    $donorProfile = Profile::factory()->create(['first_name' => 'Juana', 'last_name' => 'Dela Cruz', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1991-02-02']);
    Donor::factory()->create(['profile_id' => $donorProfile->id]);

    $component = Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData([
            'profile_id' => $donorProfile->id,
            'access' => ['app_admin' => true, 'bsf_staff' => true, 'donor' => true],
            'bsf_verified_id' => $facility->id,
            'bsf_role' => BsfStaffRole::Administrator->value,
        ]))
        ->call('submit')
        ->assertHasNoFormErrors();

    $profile = Profile::query()->where('first_name', 'Juana')->firstOrFail();
    $user = User::query()->where('profile_id', $profile->id)->firstOrFail();

    expect($user->status)->toBe(UserStatus::Unverified)
        // The owner chooses the password from the password reset link (R1.17), so nothing is forced.
        ->and($user->require_pw_change)->toBeFalse()
        ->and($user->activation_pending)->toBeTrue()
        ->and($user->verified_at)->toBeNull();

    $contact = Contact::query()->where('contact', 'juana.delacruz@example.com')->firstOrFail();

    expect($contact->claiming_user_id)->toBe($user->id)
        ->and($contact->verified_at)->toBeNull()
        ->and(DonorAccount::query()->where('user_id', $user->id)->exists())->toBeTrue();

    $adminAccount = AppAdminAccount::query()->where('user_id', $user->id)->firstOrFail();
    $staffAccount = BsfStaffAccount::query()->where('user_id', $user->id)->firstOrFail();

    expect($adminAccount->created_by)->toBe($this->admin->appAdminAccount->id)
        ->and($staffAccount->bsf_verified_id)->toBe($facility->id)
        ->and($staffAccount->role)->toBe(BsfStaffRole::Administrator->value);

    foreach (['ACCOUNT_REGISTERED', 'CONTACT_CLAIMED', 'APP_ADMIN_ACCOUNT_CREATED', 'BSF_STAFF_ACCOUNT_CREATED', 'PASSWORD_RESET_REQUESTED'] as $code) {
        $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', $code))->firstOrFail();

        expect($audit->subject_id)->toBe($user->id)
            ->and($audit->actor_id)->toBe($this->admin->id);
    }

    expect(Notification::query()->count())->toBe(0);

    $component->assertSet('result.name', $user->name);
});

function wizLinkSender(): object
{
    $sender = new class implements AccountLinkSender
    {
        /** @var list<array{contact: string, url: string, purpose: string}> */
        public array $sent = [];

        public bool $fail = false;

        public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
        {
            if ($this->fail) {
                throw new RuntimeException('delivery down');
            }

            $this->sent[] = ['contact' => $contact->contact, 'url' => $url];
        }
    };
    app()->instance(AccountLinkSender::class, $sender);

    return $sender;
}

it('sends a password reset link instead of giving anyone a password (R1.17)', function (): void {
    $sender = wizLinkSender();

    $page = Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData())
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertSee('Password reset link sent to juana.delacruz@example.com');

    $user = User::query()->whereHas('profile', fn ($q) => $q->where('first_name', 'Juana'))->firstOrFail();

    expect($sender->sent)->toHaveCount(1)
        ->and($sender->sent[0]['contact'])->toBe('juana.delacruz@example.com')
        ->and($sender->sent[0]['url'])->toContain('/password/reset/')
        // no usable password, and it is not retrievable from the page
        ->and($user->activation_pending)->toBeTrue()
        ->and($user->require_pw_change)->toBeFalse()
        ->and($page->get('result'))->not->toHaveKey('password');

    // Only the hash of the token is stored.
    $plain = basename(parse_url($sender->sent[0]['url'], PHP_URL_PATH));
    $token = AccountToken::query()->where('user_id', $user->id)->firstOrFail();

    expect($token->token_hash)->toBe(hash('sha256', $plain))->not->toBe($plain)
        ->and($token->created_by)->toBe($this->admin->id);
});

it('keeps the user when the link cannot be sent and says how to send it again (R1.17)', function (): void {
    $sender = wizLinkSender();
    $sender->fail = true;

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData())
        ->call('submit')
        ->assertSee('the password reset link could not be sent')
        ->assertSee('Send password reset link');

    expect(User::query()->whereHas('profile', fn ($q) => $q->where('first_name', 'Juana'))->exists())->toBeTrue();
});

it('links an existing profile instead of creating a new one (R1.1 via R1.16)', function (): void {
    $profile = Profile::factory()->create(['first_name' => 'Existing', 'last_name' => 'Person', 'birthdate' => '1990-01-01']);
    Donor::factory()->create(['profile_id' => $profile->id]);

    Livewire::test(CreateAccount::class)
        ->set('data', wizTypedAs($profile, [
            'contact' => 'existing.person@example.com',
            'access' => ['donor' => true],
        ]))
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(Profile::query()->count())->toBe(User::query()->count())
        ->and(User::query()->where('profile_id', $profile->id)->exists())->toBeTrue();
});

it('does not offer or link a profile that already has a user (R1.16)', function (): void {
    $owner = User::factory()->create();
    $free = Profile::factory()->create(['first_name' => 'Zed', 'last_name' => 'Searchable']);
    $taken = Profile::query()->findOrFail($owner->profile_id);
    $taken->update(['last_name' => 'Searchable']);

    $results = app(RegisterAccountAction::class)->searchProfiles('Searchable');

    expect($results->pluck('id'))->toContain($free->id)->not->toContain($taken->id);

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['profile_id' => $taken->id]))
        ->call('submit')
        ->assertHasFormErrors(['profile_id']);
});

it('blocks a contact that is verified to another account on Next (R1.2)', function (): void {
    $holder = User::factory()->withContact('taken@example.com')->create();

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'taken@example.com']))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasFormErrors(['contact']);

    expect($holder->exists)->toBeTrue()
        ->and(User::query()->count())->toBe(2);
});

it('requires the code when a fresh unsettled claim exists (R1.4)', function (): void {
    $claimant = User::factory()->create(['status' => 'UNVERIFIED']);
    Contact::create([
        'contact' => 'contested@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $claimant->id,
        'user_claimed_at' => now(),
        'created_at' => now(),
    ]);

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['contact' => 'contested@example.com']))
        ->call('submit')
        ->assertHasFormErrors(['contact']);

    expect(User::query()->count())->toBe(2);
});

it('settles a stale claim with a staleness override and registers the new user (R1.4)', function (): void {
    $claimant = User::factory()->create(['status' => 'UNVERIFIED']);
    Contact::create([
        'contact' => 'stale@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $claimant->id,
        'user_claimed_at' => now()->subHours(25),
        'created_at' => now()->subHours(25),
    ]);

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['contact' => 'stale@example.com']))
        ->call('submit')
        ->assertHasNoFormErrors();

    $newUser = User::query()->whereHas('profile', fn ($q) => $q->where('first_name', 'Juana'))->firstOrFail();

    expect(Contact::query()->where('contact', 'stale@example.com')->value('claiming_user_id'))->toBe($newUser->id);
});

it('requires at least one access (R1.16)', function (): void {
    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['access' => []]))
        ->call('submit')
        ->assertHasFormErrors(['access']);

    expect(User::query()->count())->toBe(1);
});

it('offers only the facilities and accesses the actor may grant (R1.16)', function (): void {
    $own = wizFacility('Own Facility');
    $other = wizFacility('Other Facility');
    wizFacility('Suspended Facility', BsfStatus::Suspended);

    $grantable = app(GrantableAccess::class);

    expect($grantable->facilitiesFor($this->admin)->pluck('id')->all())
        ->toEqualCanonicalizing([$own->id, $other->id]);

    $facilityAdmin = wizFacilityStaffUser($own, BsfStaffRole::Administrator->value);
    $plainStaff = wizFacilityStaffUser($own, BsfStaffRole::Staff->value);

    expect($grantable->facilitiesFor($facilityAdmin)->pluck('id')->all())->toBe([$own->id])
        ->and($grantable->canGrantAppAdmin($facilityAdmin))->toBeFalse()
        ->and($grantable->canGrantDonor($facilityAdmin))->toBeTrue()
        ->and($grantable->facilitiesFor($plainStaff))->toBeEmpty()
        ->and($grantable->canGrantBsfStaff($plainStaff, $own->id))->toBeFalse();
});

it('refuses a facility administrator granting BSF staff access for another facility (R3.3 via R1.16)', function (): void {
    $own = wizFacility('Own Facility');
    $other = wizFacility('Other Facility');
    $facilityAdmin = wizFacilityStaffUser($own, BsfStaffRole::Administrator->value);

    expect(fn () => app(RegisterAccountAction::class)->handle(
        wizNewProfileData([
            'password' => 'secret-password',
            'contacts' => [['kind' => 'EMAIL', 'contact' => 'x@example.com']],
            'access' => ['bsf_staff' => ['bsf_verified_id' => $other->id, 'role' => 'STAFF']],
        ]),
        actor: $facilityAdmin,
    ))->toThrow(AuthorizationException::class);

    expect(BsfStaffAccount::query()->where('bsf_verified_id', $other->id)->exists())->toBeFalse()
        ->and(Profile::query()->where('first_name', 'Juana')->exists())->toBeFalse();
});

it('allows a facility administrator to grant BSF staff access for their own facility (R3.3 via R1.16)', function (): void {
    $own = wizFacility('Own Facility');
    $facilityAdmin = wizFacilityStaffUser($own, BsfStaffRole::Administrator->value);

    $user = app(RegisterAccountAction::class)->handle(
        wizNewProfileData([
            'password' => 'secret-password',
            'contacts' => [['kind' => 'EMAIL', 'contact' => 'own@example.com']],
            'access' => ['bsf_staff' => ['bsf_verified_id' => $own->id, 'role' => 'STAFF']],
        ]),
        actor: $facilityAdmin,
    );

    expect(BsfStaffAccount::query()->where('user_id', $user->id)->value('bsf_verified_id'))->toBe($own->id);
});

it('refuses granting App Administrator access unless the actor is an active app admin (R1.16)', function (): void {
    $own = wizFacility('Own Facility');
    $facilityAdmin = wizFacilityStaffUser($own, BsfStaffRole::Administrator->value);
    $adminRowsBefore = AppAdminAccount::query()->count();

    expect(fn () => app(RegisterAccountAction::class)->handle(
        wizNewProfileData([
            'password' => 'secret-password',
            'contacts' => [['kind' => 'EMAIL', 'contact' => 'y@example.com']],
            'access' => ['app_admin' => true],
        ]),
        actor: $facilityAdmin,
    ))->toThrow(AuthorizationException::class);

    expect(AppAdminAccount::query()->count())->toBe($adminRowsBefore)
        ->and(Profile::query()->where('first_name', 'Juana')->exists())->toBeFalse();
});

it('refuses a suspended-facility or unknown role in an access grant (R1.16)', function (): void {
    expect(fn () => app(RegisterAccountAction::class)->handle(
        wizNewProfileData([
            'password' => 'secret-password',
            'access' => ['bsf_staff' => ['bsf_verified_id' => wizFacility('F')->id, 'role' => 'OWNER']],
        ]),
        actor: $this->admin,
    ))->toThrow(ValidationException::class);
});

it('defaults the location to Leyte, Ormoc City and its first alphabetical barangay (R1.16)', function (): void {
    $first = BarangayReference::barangays('Leyte', 'Ormoc City')[0];

    Livewire::test(CreateAccount::class)
        ->assertSet('data.sex', 'MALE')
        // The picker keeps its state as a date-time; only the date part matters.
        ->assertSet('data.birthdate', fn (string $value): bool => Carbon\Carbon::parse($value)->toDateString() === now()->subYears(16)->toDateString())
        ->assertSet('data.location', ['province' => 'Leyte', 'city' => 'Ormoc City', 'barangay' => $first]);
});

it('ships the provinces and the current province data with the page so Leyte needs no fetch (R1.16)', function (): void {
    Livewire::test(CreateAccount::class)
        ->assertSeeHtml('addressCascade')
        ->assertSee('Zamboanga del Sur')
        ->assertSee(BarangayReference::barangays('Leyte', 'Ormoc City')[0]);
});

it('serves one province cities and barangays in a single payload (R1.16)', function (): void {
    $this->getJson(route('locations.province', ['province' => 'Leyte']))
        ->assertOk()
        ->assertJsonPath('cities.0', BarangayReference::cities('Leyte')[0])
        ->assertJsonPath('barangays.Ormoc City', BarangayReference::barangays('Leyte', 'Ormoc City'));
});

it('rejects a location that is not a real province, city and barangay combination (R1.16)', function (): void {
    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['location' => ['province' => 'Leyte', 'city' => 'Ormoc City', 'barangay' => 'Nowhere']]))
        ->call('submit')
        ->assertHasFormErrors(['location']);

    expect(Profile::query()->where('first_name', 'Juana')->exists())->toBeFalse();
});

it('lists provinces, cities and barangays alphabetically from the reference file (R2.8)', function (): void {
    foreach ([BarangayReference::provinces(), BarangayReference::cities('Leyte'), BarangayReference::barangays('Leyte', 'Ormoc City')] as $names) {
        $sorted = $names;
        sort($sorted, SORT_NATURAL | SORT_FLAG_CASE);

        expect($names)->not->toBeEmpty()->and($names)->toBe($sorted);
    }

    expect(BarangayReference::cities('Leyte'))->toContain('Ormoc City');
});

it('registers the chosen place on submit when it is not stored yet (R2.8)', function (): void {
    $province = collect(BarangayReference::provinces())->first(fn (string $name): bool => $name !== 'Leyte');
    $city = BarangayReference::cities($province)[0];
    $barangay = BarangayReference::barangays($province, $city)[0];

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['location' => ['province' => $province, 'city' => $city, 'barangay' => $barangay]]))
        ->call('submit')
        ->assertHasNoFormErrors();

    $profile = Profile::query()->where('first_name', 'Juana')->firstOrFail();

    expect($profile->barangay_id)->not->toBeNull()
        ->and(BarangayRegistered::query()->find($profile->barangay_id)->name)->toBe($barangay);
});

it('serves repeated location lists from the cache instead of re-reading the file (R2.8)', function (): void {
    Cache::flush();

    $first = BarangayReference::barangays('Leyte', 'Ormoc City');
    $cacheKeys = fn (): int => collect(['provinces', 'cities:leyte', 'barangays:leyte|ormoc city'])
        ->filter(fn (string $key): bool => Cache::has('barangay_reference:'.filemtime(base_path('barangays.json')).':'.$key))
        ->count();

    expect($cacheKeys())->toBe(1);

    BarangayReference::provinces();
    BarangayReference::cities('Leyte');

    expect($cacheKeys())->toBe(3)
        ->and(BarangayReference::barangays('LEYTE', 'ormoc city'))->toBe($first);
});

it('searches existing profiles by name only, not by birthdate, in the wizard (R1.16)', function (): void {
    $person = Profile::factory()->create(['first_name' => 'Juan', 'middle_name' => 'Reyes', 'last_name' => 'Dela Cruz', 'birthdate' => '1990-03-04']);
    $action = app(RegisterAccountAction::class);

    expect($action->searchProfiles('Dela Cruz', includeBirthdate: false)->pluck('id'))->toContain($person->id)
        ->and($action->searchProfiles('juan cruz', includeBirthdate: false)->pluck('id'))->toContain($person->id)
        ->and($action->searchProfiles('1990-03-04', includeBirthdate: false))->toBeEmpty()
        ->and($action->searchProfiles('1990-03-04')->pluck('id'))->toContain($person->id);
});

it('accepts an email or a Philippine mobile number and derives the kind (R1.16)', function (string $input, ?string $kind, ?string $stored, ?string $display): void {
    $parsed = ContactNormalizer::parse($input);

    expect($parsed['kind']->value ?? null)->toBe($kind)
        ->and($parsed['value'] ?? null)->toBe($stored)
        ->and($parsed['display'] ?? null)->toBe($display);
})->with([
    'plus 63 with spaces' => ['+63 912 345 6789', 'PHONE_NUMBER', '+639123456789', '+63 912 345 6789'],
    'leading zero' => ['0912-345-6789', 'PHONE_NUMBER', '+639123456789', '+63 912 345 6789'],
    '63 prefix, no plus' => ['639123456789', 'PHONE_NUMBER', '+639123456789', '+63 912 345 6789'],
    'ten digits' => ['9123456789', 'PHONE_NUMBER', '+639123456789', '+63 912 345 6789'],
    'brackets and dots' => ['(0912) 345.6789', 'PHONE_NUMBER', '+639123456789', '+63 912 345 6789'],
    'email is lower-cased' => ['  Juana@Example.COM ', 'EMAIL', 'juana@example.com', 'juana@example.com'],
    'too short' => ['0912 345 678', null, null, null],
    'landline-like' => ['+63 2 8123 4567', null, null, null],
    'letters' => ['09ab 345 6789', null, null, null],
    'bad email' => ['juana@', null, null, null],
    'blank' => ['   ', null, null, null],
]);

it('registers with a mobile number, stores it normalized and derives the kind (R1.16)', function (): void {
    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['contact' => '0912 345 6789']))
        ->call('submit')
        ->assertHasNoFormErrors();

    $contact = Contact::query()->where('contact', '+639123456789')->firstOrFail();

    expect($contact->kind->value)->toBe('PHONE_NUMBER')
        ->and(Contact::query()->count())->toBe(1);
});

it('rejects an input that is neither an email nor a Philippine mobile number (R1.16)', function (): void {
    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['contact' => '12345']))
        ->call('submit')
        ->assertHasFormErrors(['contact']);

    expect(Profile::query()->where('first_name', 'Juana')->exists())->toBeFalse();
});

it('treats differently written forms of one number as the same contact (R1.2)', function (): void {
    User::factory()->withContact('+639123456789')->create();

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['contact' => '+63 912 345 6789']))
        ->call('submit')
        ->assertHasFormErrors(['contact']);
});

it('keeps the actor on the contact step while a claim conflict is unsettled and reveals the conflict section (R1.4)', function (): void {
    $claimant = User::factory()->create(['status' => 'UNVERIFIED']);
    Contact::create([
        'contact' => 'held@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $claimant->id,
        'user_claimed_at' => now(),
        'created_at' => now(),
    ]);

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'held@example.com']))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasFormErrors(['contact'])
        ->assertSee('Contact claim conflict');
});

it('lets the actor move past the contact step for a stale claim with nothing to enter (R1.4)', function (): void {
    $claimant = User::factory()->create(['status' => 'UNVERIFIED']);
    Contact::create([
        'contact' => 'held2@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $claimant->id,
        'user_claimed_at' => now()->subHours(25),
        'created_at' => now()->subHours(25),
    ]);

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'held2@example.com']))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasNoFormErrors();
});

it('summarises the person, contact and access on the review step without creating anything (R1.16)', function (): void {
    $facility = wizFacility('Review Facility');
    $usersBefore = User::query()->count();

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData([
            'contact' => '0912 345 6789',
            'access' => ['bsf_staff' => true, 'app_admin' => true],
            'bsf_verified_id' => $facility->id,
            'bsf_role' => BsfStaffRole::Administrator->value,
        ]))
        ->assertSee('Person (new profile)')
        ->assertSee('Last name')
        ->assertSee('Dela Cruz')
        ->assertSee('First name')
        ->assertSee('Juana')
        ->assertSee('Middle name')
        ->assertSee('Suffix')
        ->assertSee('Female')
        ->assertSee('+63 912 345 6789')
        ->assertSee('Phone number')
        ->assertSee('Administrator')
        ->assertSee('Review Facility')
        ->assertSee('Donor');

    expect(User::query()->count())->toBe($usersBefore)
        ->and(Profile::query()->where('first_name', 'Juana')->exists())->toBeFalse();
});

it('defaults the facility role to Staff with no empty option (R1.16)', function (): void {
    $form = Livewire::test(CreateAccount::class)->instance()->form;
    $role = collect($form->getFlatComponents(withHidden: true))
        ->first(fn ($component): bool => method_exists($component, 'getName') && $component->getName() === 'bsf_role');

    expect($role->getDefaultState())->toBe(BsfStaffRole::Staff->value)
        ->and($role->canSelectPlaceholder())->toBeFalse();
});

it('defaults the facility to the first alphabetical option with no empty choice (R1.16)', function (): void {
    wizFacility('Zeta Facility');
    $first = wizFacility('Alpha Facility');

    $form = Livewire::test(CreateAccount::class)->instance()->form;
    $facility = collect($form->getFlatComponents(withHidden: true))
        ->first(fn ($component): bool => method_exists($component, 'getName') && $component->getName() === 'bsf_verified_id');

    expect($facility->getDefaultState())->toBe($first->id)
        ->and($facility->canSelectPlaceholder())->toBeFalse();
});

it('requires the facility and role once BSF Staff is selected (R1.16)', function (): void {
    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['access' => ['bsf_staff' => true], 'bsf_verified_id' => null, 'bsf_role' => null]))
        ->call('submit')
        ->assertHasFormErrors(['bsf_verified_id' => 'required', 'bsf_role' => 'required']);
});

it('does not require the facility or role when BSF Staff is not selected (R1.16)', function (): void {
    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['access' => ['app_admin' => true]]))
        ->call('submit')
        ->assertHasNoFormErrors();
});

it('accepts BSF Staff with the untouched default facility and role (R1.16)', function (): void {
    $first = wizFacility('Alpha Facility');
    wizFacility('Zeta Facility');

    $page = Livewire::test(CreateAccount::class);
    $page->set('data', array_merge($page->get('data'), wizNewProfileData(['access' => ['bsf_staff' => true]])))
        ->call('submit')
        ->assertHasNoFormErrors();

    $staff = BsfStaffAccount::query()->where('bsf_verified_id', $first->id)->latest('created_at')->first();

    expect($staff->role)->toBe(BsfStaffRole::Staff->value);
});

it('restores the defaults, including facility and role, for the next user (R1.16)', function (): void {
    $first = wizFacility('Alpha Facility');

    Livewire::test(CreateAccount::class)
        ->call('registerAnother')
        ->assertSet('data.bsf_verified_id', $first->id)
        ->assertSet('data.bsf_role', BsfStaffRole::Staff->value);
});

it('settles a fresh claim with the code sent to the contact itself and registers the user verified (R1.4)', function (): void {
    $sender = new class implements OtpSender
    {
        /** @var list<array{target: Contact, code: string}> */
        public array $sent = [];

        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            $this->sent[] = ['target' => $target, 'code' => $code];
        }
    };
    app()->instance(OtpSender::class, $sender);

    $holder = User::factory()->create(['status' => 'UNVERIFIED']);
    $contested = Contact::create([
        'contact' => 'fresh-held@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $holder->id,
        'user_claimed_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ]);

    app(ContactConflictResolver::class)->issueOtp($contested);

    // The code goes to the contested contact itself, and the holder has no other verified contact.
    expect($sender->sent)->toHaveCount(1)
        ->and($sender->sent[0]['target']->is($contested))->toBeTrue();

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['contact' => 'fresh-held@example.com', 'conflict_otp' => $sender->sent[0]['code']]))
        ->call('submit')
        ->assertHasNoFormErrors();

    $newUser = User::query()->whereHas('profile', fn ($q) => $q->where('first_name', 'Juana'))->firstOrFail();

    expect($newUser->status)->toBe(UserStatus::Verified)
        ->and($contested->fresh()->claiming_user_id)->toBe($newUser->id)
        ->and($contested->fresh()->verified_at)->not->toBeNull()
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_OVERRIDE_OTP'))->count())->toBe(1);
});

it('does not register anyone when the fresh-claim code is wrong (R1.4)', function (): void {
    $holder = User::factory()->create(['status' => 'UNVERIFIED']);
    $contested = Contact::create([
        'contact' => 'fresh-held2@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $holder->id,
        'user_claimed_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ]);
    app(ContactConflictResolver::class)->issueOtp($contested);

    try {
        Livewire::test(CreateAccount::class)
            ->set('data', wizNewProfileData(['contact' => 'fresh-held2@example.com', 'conflict_otp' => '000000']))
            ->call('submit');
    } catch (ValidationException) {
        // The wrong code is rejected before anything is written.
    }

    expect($contested->fresh()->claiming_user_id)->toBe($holder->id)
        ->and(Profile::query()->where('first_name', 'Juana')->exists())->toBeFalse();
});

it('counts down to when a new code can be sent, and re-enables the button in the browser (R1.4)', function (): void {
    $holder = User::factory()->create(['status' => 'UNVERIFIED']);
    $contested = Contact::create([
        'contact' => 'live-code@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $holder->id,
        'user_claimed_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ]);
    app(ContactConflictResolver::class)->issueOtp($contested);

    $html = Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'live-code@example.com']))
        ->assertSee('You can send a new one in')
        ->html();

    // The seconds left ship with the page and tick down there; the button follows them, so it is
    // enabled the moment the code expires without any request.
    preg_match('/left: (\d+),/', $html, $left);

    expect((int) ($left[1] ?? -1))->toBeGreaterThan(280)->toBeLessThanOrEqual(300)
        ->and($html)->toContain('x-bind:disabled="left > 0 || sending"')
        ->and($html)->toContain('class="flex flex-col items-start gap-3"')
        ->and($html)->not->toContain('style="display: flex; flex-direction: column; gap: 0.75rem; align-items: flex-start;"');
});

it('asks for no code and no choice when the claim is stale, and says so on the review step (R1.4)', function (): void {
    $holder = User::factory()->create(['status' => 'UNVERIFIED']);
    Contact::create([
        'contact' => 'old-claim@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $holder->id,
        'user_claimed_at' => now()->subHours(30),
        'created_at' => now()->subHours(30),
    ]);

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'old-claim@example.com']))
        ->assertDontSee('Contact claim conflict')
        ->assertSee('An older unverified claim on this contact by another account will be replaced.');
});

it('replaces a claim that has gone stale by submit time even without a code (R1.4)', function (): void {
    $holder = User::factory()->create(['status' => 'UNVERIFIED']);
    $contested = Contact::create([
        'contact' => 'turned-stale@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $holder->id,
        'user_claimed_at' => now()->subHours(23),
        'created_at' => now()->subHours(23),
    ]);

    $page = Livewire::test(CreateAccount::class);
    $contested->update(['user_claimed_at' => now()->subHours(25)]);

    $page->set('data', wizNewProfileData(['contact' => 'turned-stale@example.com']))
        ->call('submit')
        ->assertHasNoFormErrors();

    expect($contested->fresh()->claiming_user_id)->not->toBe($holder->id)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_OVERRIDE_STALE'))->count())->toBe(1);
});

function wizPerlita(array $overrides = []): Profile
{
    return Profile::factory()->create(array_merge([
        'first_name' => 'Perlita', 'last_name' => 'Navarro', 'middle_name' => '', 'suffix' => null,
        'sex' => 'FEMALE', 'birthdate' => '1999-11-07',
    ], $overrides));
}

it('carries a typed identity that matches someone without an account over to the contact step (R1.1)', function (): void {
    $perlita = wizPerlita();
    $profilesBefore = Profile::query()->count();

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['first_name' => 'Perlita', 'last_name' => 'Navarro', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1999-11-07']))
        ->goToNextWizardStep()
        ->assertHasNoFormErrors()
        ->assertSet('data.profile_id', $perlita->id)
        ->assertSee('Input the contact of PERLITA NAVARRO.');

    expect(Profile::query()->count())->toBe($profilesBefore);
});

it('links the existing profile at submit instead of creating a second one (R1.1)', function (): void {
    $perlita = wizPerlita();
    $profilesBefore = Profile::query()->count();

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['first_name' => 'perlita', 'last_name' => 'NAVARRO', 'sex' => 'FEMALE', 'birthdate' => '1999-11-07']))
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(Profile::query()->count())->toBe($profilesBefore)
        ->and(User::query()->where('profile_id', $perlita->id)->exists())->toBeTrue();
});

it('leaves the stored address of a person matched from the typed details as it is (R1.16)', function (): void {
    $stored = BarangayReference::resolve('Leyte', 'Ormoc City', BarangayReference::barangays('Leyte', 'Ormoc City')[1]);
    $perlita = wizPerlita(['barangay_id' => $stored->id]);
    $version = $perlita->fresh()->version;

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['first_name' => 'Perlita', 'last_name' => 'Navarro', 'sex' => 'FEMALE', 'birthdate' => '1999-11-07']))
        ->call('submit')
        ->assertHasNoFormErrors();

    expect($perlita->fresh()->barangay_id)->toBe($stored->id)
        ->and($perlita->fresh()->version)->toBe($version)
        ->and(User::query()->where('profile_id', $perlita->id)->exists())->toBeTrue()
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PROFILE_UPDATED'))->where('subject_id', $perlita->id)->exists())->toBeFalse();
});
it('stops a typed identity that already has a user account (R1.1)', function (): void {
    $owner = User::factory()->create();
    $owner->profile->update(['first_name' => 'Perlita', 'last_name' => 'Navarro', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1999-11-07']);

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['first_name' => 'Perlita', 'last_name' => 'Navarro', 'middle_name' => '', 'suffix' => null, 'birthdate' => '1999-11-07']))
        ->goToNextWizardStep()
        ->assertHasFormErrors(['birthdate'])
        ->assertSee('already has a user account');
});

it('treats a different middle name as a different person (R1.1)', function (): void {
    wizPerlita();

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['first_name' => 'Perlita', 'last_name' => 'Navarro', 'middle_name' => 'Santos', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1999-11-07']))
        ->goToNextWizardStep()
        ->assertHasNoFormErrors()
        ->assertSet('data.profile_id', null);
});

it('treats a blank, a missing and a space-only middle name or suffix as the same (R1.1)', function (): void {
    $perlita = wizPerlita(['middle_name' => '', 'suffix' => null]);

    foreach ([['middle_name' => '', 'suffix' => null], ['middle_name' => '   ', 'suffix' => ''], ['middle_name' => null, 'suffix' => '  ']] as $typed) {
        expect(Profile::findByIdentity('Navarro', 'Perlita', $typed['middle_name'], $typed['suffix'], 'FEMALE', '1999-11-07')?->id)->toBe($perlita->id);
    }
});

it('treats a different suffix as a different person (R1.1)', function (): void {
    wizPerlita(['first_name' => 'Juan', 'suffix' => 'Jr.']);

    expect(Profile::findByIdentity('Navarro', 'Juan', '', 'Sr.', 'FEMALE', '1999-11-07'))->toBeNull()
        ->and(Profile::findByIdentity('Navarro', 'Juan', '', 'jr.', 'FEMALE', '1999-11-07'))->not->toBeNull();
});

it('still allows a different person who shares a name but not a birthdate (R1.1)', function (): void {
    wizPerlita();

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['first_name' => 'Perlita', 'last_name' => 'Navarro', 'sex' => 'FEMALE', 'birthdate' => '1999-07-11']))
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(Profile::query()->where('first_name', 'Perlita')->count())->toBe(2);
});

it('treats a different sex as a different person (R1.1)', function (): void {
    $perlita = wizPerlita();

    expect(Profile::findByIdentity('Navarro', 'Perlita', '', null, 'FEMALE', '1999-11-07')?->id)->toBe($perlita->id)
        ->and(Profile::findByIdentity('Navarro', 'Perlita', '', null, 'MALE', '1999-11-07'))->toBeNull()
        ->and(Profile::findByIdentity('Navarro', 'Perlita', '', null, null, '1999-11-07'))->toBeNull();

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['first_name' => 'Perlita', 'last_name' => 'Navarro', 'middle_name' => '', 'suffix' => null, 'sex' => 'MALE', 'birthdate' => '1999-11-07']))
        ->goToNextWizardStep()
        ->assertHasNoFormErrors()
        ->assertSet('data.profile_id', null);
});

it('accepts the untouched default birthdate even though it carries a time of day (R1.1)', function (): void {
    $page = Livewire::test(CreateAccount::class);

    // The picker's state is a date-time; it must still satisfy the 16-year limit.
    $page->set('data.last_name', 'Dela Cruz')
        ->set('data.first_name', 'Juana')
        ->goToNextWizardStep()
        ->assertHasNoFormErrors(['birthdate']);
});

it('accepts a birthdate on the limit day whatever time of day the picker adds (R1.1)', function (): void {
    $limit = now()->subYears(16)->toDateString();

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['birthdate' => $limit.' 23:30:00']))
        ->goToNextWizardStep()
        ->assertHasNoFormErrors(['birthdate']);
});

it('rejects a birthdate younger than 16 (R1.1)', function (): void {
    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['birthdate' => now()->subYears(16)->addDay()->toDateString()]))
        ->goToNextWizardStep()
        ->assertHasFormErrors(['birthdate']);
});

it('stores a name suffix as a Roman numeral whatever way it was written (R1.1)', function (): void {
    foreach (['Jr.' => 'II', 'Sr' => 'I', '3rd' => 'III', '' => null] as $typed => $stored) {
        $profile = Profile::factory()->create(['suffix' => $typed]);

        expect($profile->fresh()->suffix)->toBe($stored);
    }
});

it('matches an existing person whichever way the suffix is written (R1.1)', function (): void {
    $juan = wizPerlita(['first_name' => 'Juan', 'suffix' => 'Jr.']);

    expect($juan->fresh()->suffix)->toBe('II');

    foreach (['II', 'Jr', 'jr.', 'Junior', '2nd'] as $typed) {
        expect(Profile::findByIdentity('Navarro', 'Juan', '', $typed, 'FEMALE', '1999-11-07')?->id)->toBe($juan->id);
    }

    expect(Profile::findByIdentity('Navarro', 'Juan', '', 'Sr.', 'FEMALE', '1999-11-07'))->toBeNull();
});

it('refuses a suffix that is not generational at step 1 (R1.1)', function (string $suffix): void {
    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['suffix' => $suffix]))
        ->goToNextWizardStep()
        ->assertHasFormErrors(['suffix']);
})->with(['a profession' => ['MD'], 'a doctorate' => ['Ph.D'], 'past the limit' => ['101'], 'free text' => ['the great']]);

it('refuses to store a suffix that is not generational, whichever path writes it (R1.1)', function (): void {
    expect(fn () => Profile::factory()->create(['suffix' => 'MD']))->toThrow(InvalidArgumentException::class);
});

it('never throws when someone types a non-generational suffix into the identity lookup (R1.1)', function (): void {
    expect(Profile::findByIdentity('Navarro', 'Perlita', '', 'MD', 'FEMALE', '1999-11-07'))->toBeNull();
});
/**
 * A fresh claim by another account with a code already sent to the contested contact.
 *
 * @return array{0: Contact, 1: User, 2: string}
 */
function wizFreshClaimWithCode(string $email): array
{
    $sender = new class implements OtpSender
    {
        public ?string $code = null;

        public function send(Contact $target, string $code, DateTimeInterface $expiresAt): void
        {
            $this->code = $code;
        }
    };
    app()->instance(OtpSender::class, $sender);

    $holder = User::factory()->create(['status' => 'UNVERIFIED']);
    $contested = Contact::create(['contact' => $email, 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subHour(), 'created_at' => now()->subHour()]);
    app(ContactConflictResolver::class)->issueOtp($contested);

    return [$contested, $holder, $sender->code];
}

it('verifies the code at step 2 and releases nothing until the user is created (R1.4)', function (): void {
    [$contested, $holder, $code] = wizFreshClaimWithCode('proof@example.com');

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'proof@example.com', 'conflict_otp' => $code]))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasNoFormErrors()
        ->assertSet('conflictProofs', fn (array $proofs): bool => isset($proofs['proof@example.com']) && $proofs['proof@example.com']['claimant'] === $holder->id);

    // Still the holder's: nothing was released and nothing audited.
    expect($contested->fresh()->claiming_user_id)->toBe($holder->id)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_OVERRIDE_OTP'))->count())->toBe(0);
});

it('stops Next on step 2 when the code is wrong (R1.4)', function (): void {
    wizFreshClaimWithCode('wrong@example.com');

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'wrong@example.com', 'conflict_otp' => '000000']))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasFormErrors(['conflict_otp'])
        ->assertSet('conflictProofs', []);
});

it('stops Next on step 2 when the code has expired (R1.4)', function (): void {
    [, , $code] = wizFreshClaimWithCode('expired@example.com');
    $this->travel(6)->minutes();

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'expired@example.com', 'conflict_otp' => $code]))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasFormErrors(['contact']);
});

it('creates the user with the proof even after the code itself has expired (R1.4)', function (): void {
    [$contested, $holder, $code] = wizFreshClaimWithCode('late@example.com');

    $page = Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'late@example.com', 'conflict_otp' => $code]))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasNoFormErrors();

    // The 5-minute code is long gone by the time Create is clicked, inside the proof window.
    $this->travel(10)->minutes();

    $page->call('submit')->assertHasNoFormErrors();

    $newUser = User::query()->whereHas('profile', fn ($q) => $q->where('first_name', 'Juana'))->firstOrFail();

    expect($newUser->status)->toBe(UserStatus::Verified)
        ->and($contested->fresh()->claiming_user_id)->toBe($newUser->id)
        ->and(Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'CONTACT_OVERRIDE_OTP'))->count())->toBe(1)
        ->and($page->get('conflictProofs'))->toBe([]);
});

it('asks for the code again once the proof is older than 15 minutes (R1.4)', function (): void {
    [$contested, $holder, $code] = wizFreshClaimWithCode('stale-proof@example.com');

    $page = Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'stale-proof@example.com', 'conflict_otp' => $code]))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasNoFormErrors();

    $this->travel(16)->minutes();

    $page->call('submit')->assertHasFormErrors(['contact']);

    expect($contested->fresh()->claiming_user_id)->toBe($holder->id)
        ->and(Profile::query()->where('first_name', 'Juana')->exists())->toBeFalse();
});

it('does not honour a proof for a claim that has changed since (R1.4)', function (): void {
    [$contested, $holder, $code] = wizFreshClaimWithCode('changed@example.com');

    $page = Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'changed@example.com', 'conflict_otp' => $code]))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasNoFormErrors();

    // Someone else claims it in the meantime, and the original code has expired.
    $contested->update(['claiming_user_id' => User::factory()->create()->id, 'user_claimed_at' => now()->subMinutes(30)]);
    $this->travel(6)->minutes();

    $page->call('submit')->assertHasFormErrors(['contact']);

    expect(Profile::query()->where('first_name', 'Juana')->exists())->toBeFalse();
});

it('does not let the browser set a proof (R1.4)', function (): void {
    expect(fn () => Livewire::test(CreateAccount::class)->set('conflictProofs', ['x@example.com' => ['claimant' => 1, 'claimed_at' => 'x', 'verified_at' => now()->toIso8601String()]]))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('replaces the contact field with the claim section while a fresh claim holds the contact (R1.4)', function (): void {
    [, , $code] = wizFreshClaimWithCode('held-view@example.com');

    $page = Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'held-view@example.com']))
        ->goToWizardStep(2)
        ->goToNextWizardStep();

    $page->assertSee('Contact claim conflict')
        ->assertSee('Contact: held-view@example.com')
        ->assertSee('Use another contact')
        ->assertDontSee('name@example.com or +63 912 345 6789');
});

it('brings the contact field back, prefilled, when staff choose to use another contact (R1.4)', function (): void {
    wizFreshClaimWithCode('typo@example.com');

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'typo@example.com']))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertSee('Contact claim conflict')
        ->set('editingContact', true)
        ->assertDontSee('Contact claim conflict')
        ->assertSet('data.contact', 'typo@example.com')
        ->assertSee('name@example.com or +63 912 345 6789');
});

it('moves on with a different contact after choosing to use another one (R1.4)', function (): void {
    wizFreshClaimWithCode('typo2@example.com');

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'typo2@example.com']))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->set('editingContact', true)
        ->set('data.contact', 'someone-else@example.com')
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertHasNoFormErrors()
        ->assertSet('editingContact', false);
});

it('shows the claim section again if the same held contact is submitted after choosing to use another (R1.4)', function (): void {
    wizFreshClaimWithCode('same-again@example.com');

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'same-again@example.com']))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->set('editingContact', true)
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertSet('editingContact', false)
        ->assertSee('Contact claim conflict');
});

it('shows an existing profile stored photo, or its default, on the contact step (R1.1)', function (): void {
    $withPhoto = Profile::factory()->create(['first_name' => 'Ana', 'last_name' => 'Lopez', 'sex' => 'FEMALE', 'profile_img' => 'profiles/ana.jpg']);
    $without = Profile::factory()->create(['first_name' => 'Ben', 'last_name' => 'Tan', 'sex' => 'MALE', 'profile_img' => null]);

    Livewire::test(CreateAccount::class)
        ->set('data.profile_id', $withPhoto->id)
        ->assertSeeHtml('/storage/profiles/ana.jpg');

    Livewire::test(CreateAccount::class)
        ->set('data.profile_id', $without->id)
        ->assertSeeHtml('/images/avatars/default.svg');
});

function wizProfileSelect(): Select
{
    $form = Livewire::test(CreateAccount::class)->instance()->form;

    return collect($form->getFlatComponents(withHidden: true))
        ->first(fn ($field): bool => method_exists($field, 'getName') && $field->getName() === 'profile_id');
}

it('shows each search result as a row with the person picture, name, sex and birthdate (R1.16)', function (): void {
    $person = Profile::factory()->create(['first_name' => 'Maria', 'middle_name' => '', 'last_name' => 'Santos', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1992-05-06', 'profile_img' => null]);

    $select = wizProfileSelect();
    $row = $select->getSearchResults('Santos')[$person->id];

    expect($select->isHtmlAllowed())->toBeTrue()
        ->and($row)->toContain('<img src="'.e(Profile::defaultAvatarUrl()).'"')
        ->toContain('MARIA SANTOS')
        ->toContain('Female · May 6, 1992')
        // Taller than a plain text row, so the picture is clear.
        ->toContain('width="44" height="44"');
});

it('escapes names in the search result, which is rendered as HTML (R1.16)', function (): void {
    $person = Profile::factory()->create(['first_name' => '<b>Bold</b>', 'last_name' => 'Tester', 'profile_img' => null]);

    $row = wizProfileSelect()->getSearchResults('Tester')[$person->id];

    expect($row)->toContain('&lt;B&gt;BOLD&lt;/B&gt; TESTER')
        ->not->toContain('<B>BOLD');
});

it('marks a blocked person in the search result and in the chosen value, and nobody else (R1.16, R2.2)', function (): void {
    $blocked = Profile::factory()->create(['first_name' => 'Bea', 'last_name' => 'Marked', 'block_status' => 'BLOCKED', 'profile_img' => null]);
    $active = Profile::factory()->create(['first_name' => 'Ben', 'last_name' => 'Marked', 'profile_img' => null]);

    $select = wizProfileSelect();
    $results = $select->getSearchResults('Marked');

    expect($results[$blocked->id])->toContain('Blocked')
        ->and($results[$active->id])->not->toContain('Blocked');

    $select->state($blocked->id);

    expect($select->getOptionLabel())->toContain('Blocked');
});

it('does not grant donor access to someone with no donor record (R1.16)', function (): void {
    $accountsBefore = DonorAccount::query()->count();

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['access' => ['donor' => true]]))
        ->call('submit')
        ->assertHasFormErrors(['access']);

    expect(DonorAccount::query()->count())->toBe($accountsBefore)
        ->and(Profile::query()->where('first_name', 'Juana')->exists())->toBeFalse();
});

it('stops Next on step 3 when donor access is ticked for someone with no donor record (R1.16)', function (): void {
    $person = Profile::factory()->create(['first_name' => 'No', 'last_name' => 'Record']);

    Livewire::test(CreateAccount::class)
        ->fillForm(['profile_id' => $person->id, 'contact' => 'norecord@example.com', 'access' => ['donor' => true]])
        ->goToWizardStep(3)
        ->goToNextWizardStep()
        ->assertHasFormErrors(['access']);
});

it('grants donor access to an existing donor who has no account yet (R1.16)', function (): void {
    $profile = Profile::factory()->create(['first_name' => 'Has', 'last_name' => 'Record', 'birthdate' => '1990-01-01']);
    Donor::factory()->create(['profile_id' => $profile->id]);

    Livewire::test(CreateAccount::class)
        ->set('data', wizTypedAs($profile, ['contact' => 'hasrecord@example.com', 'access' => ['donor' => true]]))
        ->call('submit')
        ->assertHasNoFormErrors();

    $user = User::query()->where('profile_id', $profile->id)->firstOrFail();

    expect(DonorAccount::query()->where('user_id', $user->id)->exists())->toBeTrue();
});

it('shows the donor option disabled with the reason when there is no donor record, enabled when there is (R1.16)', function (): void {
    $without = Profile::factory()->create(['first_name' => 'Without', 'last_name' => 'Record']);
    $with = Profile::factory()->create(['first_name' => 'With', 'last_name' => 'Record']);
    Donor::factory()->create(['profile_id' => $with->id]);

    Livewire::test(CreateAccount::class)
        ->fillForm(['profile_id' => $without->id])
        ->assertSee('Needs an existing donor record, created at a first donation attempt. This person has none yet.');

    Livewire::test(CreateAccount::class)
        ->fillForm(['profile_id' => $with->id])
        ->assertDontSee('Needs an existing donor record');

    // A person who has not been created yet has no donor record either.
    Livewire::test(CreateAccount::class)
        ->assertSee('Needs an existing donor record');
});

it('refuses a registration that names no access, so nothing defaults to a donor account (R1.16)', function (): void {
    $actor = User::factory()->withAppAdmin()->create();
    $this->actingAs($actor);

    expect(fn () => app(RegisterAccountAction::class)->handle(
        wizNewProfileData(['contacts' => [['kind' => 'EMAIL', 'contact' => 'noaccess@example.com']], 'access' => null]),
        actor: $actor,
    ))->toThrow(ValidationException::class, 'Choose at least one access');

    expect(Contact::query()->where('contact', 'noaccess@example.com')->exists())->toBeFalse();
});

it('checks the code as soon as it is complete and leaves Next to the actor (R1.4)', function (): void {
    [$contested, $holder, $code] = wizFreshClaimWithCode('auto-proof@example.com');

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'auto-proof@example.com', 'conflict_otp' => $code]))
        ->goToWizardStep(2)
        ->call('verifyConflictCode')
        ->assertHasNoErrors()
        ->assertSet('conflictProofs', fn (array $proofs): bool => isset($proofs['auto-proof@example.com']));

    expect($contested->fresh()->claiming_user_id)->toBe($holder->id);
});

it('shows why a completed code is wrong without moving the wizard on (R1.4)', function (): void {
    wizFreshClaimWithCode('auto-wrong@example.com');

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'auto-wrong@example.com', 'conflict_otp' => '000000']))
        ->goToWizardStep(2)
        ->call('verifyConflictCode')
        ->assertHasErrors(['data.conflict_otp'])
        ->assertSet('conflictProofs', []);
});

it('hides the code boxes until a code has been sent, then shows them (R1.4)', function (): void {
    $holder = User::factory()->create(['status' => 'UNVERIFIED']);
    $contested = Contact::create(['contact' => 'not-sent@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $holder->id, 'user_claimed_at' => now()->subHour(), 'created_at' => now()->subHour()]);

    $page = Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'not-sent@example.com']))
        ->goToWizardStep(2)
        ->goToNextWizardStep()
        ->assertSee('Contact claim conflict')
        ->assertDontSee('Code sent to the contact');

    app(ContactConflictResolver::class)->issueOtp($contested);

    $page->call('$refresh')->assertSee('Code sent to the contact');

    expect($page->html())
        ->toContain('h-14 px-0! text-center text-2xl!')
        ->not->toContain('style="text-align: center; padding-inline: 0;');
});

it('holds Next while the claim on the contact is unsettled and frees it once the code is verified (R1.4)', function (): void {
    [, , $code] = wizFreshClaimWithCode('hold-next@example.com');

    $page = Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['contact' => 'hold-next@example.com', 'conflict_otp' => $code]))
        ->goToWizardStep(2)
        ->call('$refresh');

    expect($page->instance()->claimBlocksNext())->toBeTrue();

    $page->call('verifyConflictCode');

    expect($page->instance()->claimBlocksNext())->toBeFalse();
});

it('sends the wizard back to step 1 with the reason when a picked profile got an account meanwhile (R1.16)', function (): void {
    $person = Profile::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos']);

    $page = Livewire::test(CreateAccount::class)->set('data.profile_id', $person->id);

    // A colleague registers them between the search and the check.
    User::factory()->create(['profile_id' => $person->id]);

    $page->call('checkPickedProfile')
        ->assertHasErrors(['data.profile_id'])
        ->assertDispatched('wizard-profile-rejected')
        ->assertSet('data.profile_id', null);
});

it('does not offer BSF Staff when no facility is active, and says why (R1.16)', function (): void {
    wizFacility('Suspended Facility', BsfStatus::Suspended);
    wizFacility('Decommissioned Facility', BsfStatus::Decommissioned);

    $page = Livewire::test(CreateAccount::class);
    $toggle = collect($page->instance()->form->getFlatComponents(withHidden: true))
        ->first(fn ($component): bool => method_exists($component, 'getName') && $component->getName() === 'bsf_staff');

    expect($toggle->isDisabled())->toBeTrue()
        ->and($page->html())->toContain('There is no active verified facility to grant access for.');
});

it('offers BSF Staff again once a facility is active (R1.16)', function (): void {
    wizFacility('Suspended Facility', BsfStatus::Suspended);
    wizFacility('Open Facility');

    $page = Livewire::test(CreateAccount::class);
    $toggle = collect($page->instance()->form->getFlatComponents(withHidden: true))
        ->first(fn ($component): bool => method_exists($component, 'getName') && $component->getName() === 'bsf_staff');

    expect($toggle->isDisabled())->toBeFalse()
        ->and($page->html())->not->toContain('There is no active verified facility to grant access for.');
});

it('refuses to create BSF Staff access for a facility that is not active, even if the request asks for it (R1.16)', function (): void {
    $suspended = wizFacility('Suspended Facility', BsfStatus::Suspended);
    $usersBefore = User::query()->count();

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['access' => ['bsf_staff' => true], 'bsf_verified_id' => $suspended->id, 'bsf_role' => BsfStaffRole::Staff->value]))
        ->call('submit')
        ->assertHasErrors();

    expect(User::query()->count())->toBe($usersBefore)
        ->and(BsfStaffAccount::query()->where('bsf_verified_id', $suspended->id)->exists())->toBeFalse();
});

function wizBlockedPerson(): Profile
{
    return Profile::factory()->create(['first_name' => 'Blocked', 'last_name' => 'Person', 'sex' => 'MALE', 'birthdate' => '1990-01-01', 'block_status' => 'BLOCKED']);
}

it('refuses to register a blocked person unless they asked to be, and leaves them blocked (R1.16, R2.2)', function (): void {
    $profile = wizBlockedPerson();

    expect(fn () => app(RegisterAccountAction::class)->handle(
        wizNewProfileData(['profile_id' => $profile->id, 'access' => ['app_admin' => true]]),
        actor: $this->admin,
    ))->toThrow(ValidationException::class, 'profile is blocked');

    expect($profile->fresh()->block_status->value)->toBe('BLOCKED')
        ->and($profile->fresh()->users()->exists())->toBeFalse();
});

it('unblocks a blocked person as part of registering them, audited with the registration reason (R1.16, R2.2, R2.3)', function (): void {
    $profile = wizBlockedPerson();

    $user = app(RegisterAccountAction::class)->handle(
        wizNewProfileData(['profile_id' => $profile->id, 'unblock_blocked' => true, 'access' => ['app_admin' => true]]),
        actor: $this->admin,
    );

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'PROFILE_UNBLOCKED'))->firstOrFail();

    expect($profile->fresh()->block_status->value)->toBe('ACTIVE')
        ->and($profile->fresh()->users()->exists())->toBeTrue()
        ->and($user->profile_id)->toBe($profile->id)
        ->and($audit->details['reason'])->toBe('registration')
        ->and($audit->actor_id)->toBe($this->admin->id)
        ->and(Notification::query()->whereHas('type', fn ($q) => $q->where('code', 'PROFILE_UNBLOCKED'))->exists())->toBeFalse();
});

it('keeps the profile blocked when the registration fails after the unblock was decided (R1.16, R2.2)', function (): void {
    $profile = wizBlockedPerson();

    // An unknown role fails the access grant, so nothing is saved, the unblock included.
    expect(fn () => app(RegisterAccountAction::class)->handle(
        wizNewProfileData(['profile_id' => $profile->id, 'unblock_blocked' => true, 'access' => ['bsf_staff' => ['bsf_verified_id' => wizFacility('Fail')->id, 'role' => 'OWNER']]]),
        actor: $this->admin,
    ))->toThrow(ValidationException::class);

    expect($profile->fresh()->block_status->value)->toBe('BLOCKED');
});

it('tells the registrant a matched person is blocked and asks them to confirm on the Review step (R1.16, R2.2)', function (): void {
    $profile = wizBlockedPerson();

    Livewire::test(CreateAccount::class)
        ->fillForm(wizNewProfileData(['last_name' => 'Person', 'first_name' => 'Blocked', 'sex' => 'MALE', 'birthdate' => '1990-01-01', 'access' => ['app_admin' => true]]))
        ->goToWizardStep(2)
        ->assertSet('data.profile_id', $profile->id)
        ->assertNotified("This person's profile is blocked");
});

it('does not register a blocked person from the wizard without the confirmation, and does with it (R1.16, R2.2)', function (): void {
    $profile = wizBlockedPerson();
    $data = wizTypedAs($profile, ['access' => ['app_admin' => true], 'contact' => 'blocked.person@example.com']);

    Livewire::test(CreateAccount::class)
        ->set('data', $data)
        ->call('submit')
        ->assertHasErrors('data.unblock_blocked');

    expect($profile->fresh()->block_status->value)->toBe('BLOCKED');

    Livewire::test(CreateAccount::class)
        ->set('data', [...$data, 'unblock_blocked' => true])
        ->call('submit')
        ->assertHasNoErrors();

    expect($profile->fresh()->block_status->value)->toBe('ACTIVE');
});

it('does not let an app admin pick a person with no account from a list: they type the details instead (R1.18)', function (): void {
    $person = Profile::factory()->create(['first_name' => 'Maria', 'last_name' => 'Santos']);
    Donor::factory()->create(['profile_id' => $person->id]);

    Livewire::test(CreateAccount::class)
        ->set('data.profile_id', $person->id)
        ->call('checkPickedProfile')
        ->assertHasErrors(['data.profile_id'])
        ->assertDispatched('wizard-profile-rejected')
        ->assertSet('data.profile_id', null);

    Livewire::test(CreateAccount::class)
        ->fillForm(wizTypedAs($person))
        ->goToWizardStep(2)
        ->assertSet('data.profile_id', $person->id)
        ->assertNotNotified();
});

it('sends nothing to a mobile number, and tells staff to ask the person to use Forgot password (R1.9, R1.17)', function (): void {
    $sender = wizLinkSender();

    Livewire::test(CreateAccount::class)
        ->set('data', wizNewProfileData(['contact' => '0912 345 6789']))
        ->call('submit')
        ->assertHasNoFormErrors()
        ->assertSet('result.link_sent', false)
        ->assertSet('result.by_code', true)
        ->assertSee('No link is sent to a mobile number');

    $user = User::query()->whereHas('profile', fn ($q) => $q->where('first_name', 'Juana'))->firstOrFail();

    expect($sender->sent)->toBeEmpty()
        ->and($user->activation_pending)->toBeTrue()
        ->and(AccountToken::query()->count())->toBe(0);
});
