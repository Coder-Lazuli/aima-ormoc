<?php

use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Facility\Pages\RegisterAccount;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use App\Filament\Facility\Resources\Accounts\Pages\ListFacilityAccounts;
use App\Filament\Facility\Resources\Accounts\Pages\ViewFacilityAccount;
use App\Models\AccountToken;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\User;
use App\Services\Access\ManageableAccounts;
use App\Services\AccountLinks\AccountLinkSender;
use Carbon\CarbonInterface;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Tabs;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * R1.18 on the facility panel: the Accounts list and details page over the people the actor
 * reaches. A blood bank sees every donor and a facility administrator also their own staff;
 * blood station staff get no page, and blood stations never see donors (R4.4).
 */
beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $this->bank = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value, 'display_name' => 'Bank One'])->fresh();
    $this->otherBank = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value, 'display_name' => 'Bank Two'])->fresh();
    $this->station = BsfVerified::factory()->create(['kind' => BsfKind::BloodStation->value, 'status' => BsfStatus::Active->value, 'display_name' => 'Station One'])->fresh();
});

function fa_staff(BsfVerified $facility, BsfStaffRole $role): User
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

function fa_signIn(User $user, BsfVerified $facility): void
{
    Auth::guard('facility')->login($user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($facility);
}

function fa_donorWithAccount(): User
{
    $user = User::factory()->create();
    DonorAccount::factory()->create(['user_id' => $user->id]);

    return $user->fresh();
}

function fa_donorRecordOnly(): User
{
    $user = User::factory()->create();
    Donor::factory()->create(['profile_id' => $user->profile_id]);

    return $user->fresh();
}

it('offers contact row verification to facility staff without offering administrator revocation', function (): void {
    $donor = fa_donorWithAccount();
    $contact = Contact::factory()->claimedBy($donor->id)->create(['verified_at' => null]);
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);
    $action = fn (string $name): TestAction => TestAction::make($name)
        ->schemaComponent('contacts.contact_rows.'.$contact->id.'.contactActions', schema: 'infolist');

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->assertActionEnabled(TestAction::make('addContact')->schemaComponent('contacts', schema: 'infolist'))
        ->assertActionEnabled($action('verifyContact'))
        ->assertActionEnabled($action('replaceContact'))
        ->assertActionHidden($action('revokeContact'))
        ->mountAction($action('verifyContact'))
        ->assertSchemaComponentDoesNotExist('contact_id', 'mountedActionSchema0')
        ->assertSee($contact->contact);
});

/** The accounts (user ids) the resource's query returns for the signed-in actor; people with no account are left out. */
function fa_listed(): array
{
    return FacilityAccountResource::getEloquentQuery()->get()->map(fn (Profile $profile): ?int => $profile->user?->id)->filter()->values()->all();
}

/** Every person (profile id) the resource's query returns, with or without an account. */
function fa_listedPeople(): array
{
    return FacilityAccountResource::getEloquentQuery()->pluck('profiles.id')->all();
}

function fa_noAccountDonor(): Profile
{
    $profile = Profile::factory()->create();
    Donor::factory()->create(['profile_id' => $profile->id]);

    return $profile;
}

it('lists every donor for a blood bank, with or without Donor access, and nobody else (R1.18)', function (): void {
    $staff = fa_staff($this->bank, BsfStaffRole::Staff);
    $withAccount = fa_donorWithAccount();
    $recordOnly = fa_donorRecordOnly();
    $nonDonor = User::factory()->create();
    $colleague = fa_staff($this->bank, BsfStaffRole::Staff);
    fa_signIn($staff, $this->bank);

    expect(fa_listed())->toContain($withAccount->id, $recordOnly->id)
        ->and(fa_listed())->not->toContain($nonDonor->id, $colleague->id);
});

it('adds the administrator\'s own facility staff, including an app admin working there (R1.18)', function (): void {
    $admin = fa_staff($this->bank, BsfStaffRole::Administrator);
    $own = fa_staff($this->bank, BsfStaffRole::Staff);
    $foreign = fa_staff($this->otherBank, BsfStaffRole::Staff);
    $appAdminHere = fa_staff($this->bank, BsfStaffRole::Staff);
    AppAdminAccount::create(['user_id' => $appAdminHere->id, 'suspended' => false]);
    fa_signIn($admin, $this->bank);

    expect(fa_listed())->toContain($own->id, $appAdminHere->id)
        ->and(fa_listed())->not->toContain($foreign->id);
});

it('lists only their own staff for a blood station administrator, and no donor (R1.18, R4.4)', function (): void {
    $admin = fa_staff($this->station, BsfStaffRole::Administrator);
    $own = fa_staff($this->station, BsfStaffRole::Staff);
    $donor = fa_donorWithAccount();
    $recordOnly = fa_donorRecordOnly();
    fa_signIn($admin, $this->station);

    expect(fa_listed())->toContain($own->id)
        ->and(fa_listed())->not->toContain($donor->id, $recordOnly->id);
});

it('gives the list the same answer as the reach rule for every kind of person (R1.18)', function (): void {
    $people = [
        'donor account' => fa_donorWithAccount(),
        'donor record' => fa_donorRecordOnly(),
        'own staff' => fa_staff($this->bank, BsfStaffRole::Staff),
        'station staff' => fa_staff($this->station, BsfStaffRole::Staff),
        'other bank staff' => fa_staff($this->otherBank, BsfStaffRole::Staff),
        'no access' => User::factory()->create(),
    ];
    $stationDonor = fa_donorWithAccount();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $stationDonor->id, 'bsf_verified_id' => $this->station->id, 'role' => 'STAFF', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);
    $people['donor at a station'] = $stationDonor->fresh();

    $actors = [
        [fa_staff($this->bank, BsfStaffRole::Staff), $this->bank],
        [fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank],
        [fa_staff($this->station, BsfStaffRole::Administrator), $this->station],
        [fa_staff($this->station, BsfStaffRole::Staff), $this->station],
        [User::factory()->withAppAdmin()->create(), $this->bank],
    ];

    foreach ($actors as [$actor, $facility]) {
        fa_signIn($actor, $facility);
        $listed = fa_listed();

        foreach ($people as $label => $person) {
            expect(in_array($person->id, $listed, true))->toBe(app(ManageableAccounts::class)->canView($actor, $person), "list and canView disagree for {$label}");
        }
    }
});

it('gives the Accounts page to blood bank staff and administrators and blood station administrators, not to blood station staff (R1.18, R4.4)', function (): void {
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);
    expect(FacilityAccountResource::canViewAny())->toBeTrue();

    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);
    expect(FacilityAccountResource::canViewAny())->toBeTrue();

    fa_signIn(fa_staff($this->station, BsfStaffRole::Administrator), $this->station);
    expect(FacilityAccountResource::canViewAny())->toBeTrue();

    fa_signIn(fa_staff($this->station, BsfStaffRole::Staff), $this->station);
    expect(FacilityAccountResource::canViewAny())->toBeFalse();
});

it('shows the list to a blood bank, with its register action, and refuses blood station staff (R1.18)', function (): void {
    $donor = fa_donorWithAccount();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);

    Livewire::test(ListFacilityAccounts::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$donor->profile])
        ->assertActionVisible('register');

    fa_signIn(fa_staff($this->station, BsfStaffRole::Staff), $this->station);

    Livewire::test(ListFacilityAccounts::class)->assertForbidden();
});

it('opens the details page for someone reached and refuses anyone else (R1.18)', function (): void {
    $donor = fa_donorWithAccount();
    $nonDonor = User::factory()->create();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])->assertSuccessful();

    Livewire::test(ViewFacilityAccount::class, ['record' => $nonDonor->profile_id])->assertNotFound();
});

it('shows the details page as a person card with details, contacts and access tabs (R1.18)', function (): void {
    $donor = fa_donorWithAccount();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    $page = Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->assertSeeHtml('data-person-card')
        ->assertSee($donor->profile->full_name)
        ->assertSee('Member since')
        ->assertSee('Age')
        ->assertSee('Details');

    $tabs = $page->instance()->getSchema('infolist')->getComponent('personTabs');

    expect($tabs)->toBeInstanceOf(Tabs::class)
        ->and(collect($tabs->getChildSchema()->getComponents())->map->getLabel()->all())
        ->toBe(['Details', 'Contacts', 'Access']);
});

it('keeps the donor page link visible and puts the rest, edit profile included, in a kebab menu', function (): void {
    $donor = fa_donorWithAccount();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);

    $actions = Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->instance()
        ->getCachedHeaderActions();

    expect(collect($actions)->filter(fn ($action): bool => $action instanceof Action)->map->getName()->values()->all())
        ->toBe(['donorPage'])
        ->and($actions[1])->toBeInstanceOf(ActionGroup::class)
        ->and(array_keys($actions[1]->getFlatActions()))
        ->toContain('editProfile', 'addAccess', 'sendLink', 'blockProfile', 'unblockProfile', 'registerAccount');
});

it('shows a blood bank everything a donor holds, but offers no change to a station access or an app admin one (R1.18)', function (): void {
    $donor = fa_donorWithAccount();
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $donor->id, 'bsf_verified_id' => $this->station->id, 'role' => 'ADMINISTRATOR', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->assertSuccessful()
        ->assertSee('Station One')
        ->assertSee('Donor')
        ->assertActionVisible(TestAction::make('suspendDonorAccess')->schemaComponent('donor_access', schema: 'infolist'))
        ->assertActionHidden(TestAction::make('suspendStaffAccess')->schemaComponent('staff_access', schema: 'infolist'));
});

it('keeps the facility filter of the list for app admins only (R1.18)', function (): void {
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);

    Livewire::test(ListFacilityAccounts::class)->assertTableFilterHidden('facility');
});

it('shows an app admin who is also a donor read-only to a blood bank: no profile or contact changes (R1.18)', function (): void {
    $donor = fa_donorWithAccount();
    AppAdminAccount::create(['user_id' => $donor->id, 'suspended' => false]);
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->assertSuccessful()
        ->assertSee('App Administrator')
        ->assertActionHidden('editProfile')
        ->assertActionHidden('sendLink')
        ->assertActionHidden(TestAction::make('suspendAdminAccess')->schemaComponent('app_admin_access', schema: 'infolist'))
        ->assertDontSee('Replace unverified')
        ->assertDontSee('Revoke');

    // The contact buttons are not offered because the person is not theirs to change.
    expect(app(ManageableAccounts::class)->canManage(Filament::auth()->user(), $donor))->toBeFalse();
});

it('lets a blood bank change an ordinary donor\'s profile and contacts from the details page (R1.18)', function (): void {
    $donor = fa_donorWithAccount();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->assertActionVisible('editProfile')
        ->assertActionVisible(TestAction::make('addContact')->schemaComponent('contacts', schema: 'infolist'));
});

function fa_audit(string $code): ?Audit
{
    return Audit::query()->whereHas('action', fn ($q) => $q->where('code', $code))->latest('id')->first();
}

it('lets a blood bank administrator suspend and reactivate a donor, audited with their role, and tells the donor (R1.18, R2.1)', function (): void {
    $donor = fa_donorWithAccount();
    $admin = fa_staff($this->bank, BsfStaffRole::Administrator);
    fa_signIn($admin, $this->bank);
    $action = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('donor_access', schema: 'infolist');

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->callAction($action('suspendDonorAccess'), ['reason' => 'Misuse of the directory'])
        ->assertHasNoActionErrors();

    $audit = fa_audit('DONOR_ACCOUNT_SUSPENDED');

    expect($donor->donorAccount->fresh()->active_status->value)->toBe('SUSPENDED')
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($audit->actor_role->value)->toBe('BLOOD_BANK_ADMINISTRATOR')
        ->and($audit->details['reason'])->toBe('Misuse of the directory')
        ->and(Notification::query()->whereHas('type', fn ($q) => $q->where('code', 'DONOR_ACCOUNT_SUSPENDED'))->exists())->toBeTrue();

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->callAction($action('reactivateDonorAccess'), ['reason' => 'Resolved'])
        ->assertHasNoActionErrors();

    expect($donor->donorAccount->fresh()->active_status->value)->toBe('ACTIVE')
        ->and(Notification::query()->whereHas('type', fn ($q) => $q->where('code', 'DONOR_ACCOUNT_REACTIVATED'))->exists())->toBeTrue();
});

it('does not offer plain blood bank staff the donor suspend or reactivate (R1.18)', function (): void {
    $donor = fa_donorWithAccount();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->assertSuccessful()
        ->assertDontSee('Suspend')
        ->assertDontSee('Reactivate');
});

it('lets a facility administrator suspend, reactivate and change the role of their own staff, with only the role offered (R1.18, R3.3)', function (): void {
    $admin = fa_staff($this->bank, BsfStaffRole::Administrator);
    $colleague = fa_staff($this->bank, BsfStaffRole::Staff);
    fa_signIn($admin, $this->bank);
    $action = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('staff_access', schema: 'infolist');

    Livewire::test(ViewFacilityAccount::class, ['record' => $colleague->profile_id])
        ->callAction($action('suspendStaffAccess'), ['reason' => 'On leave'])
        ->assertHasNoActionErrors();

    expect($colleague->bsfStaffAccount->fresh()->suspended)->toBeTrue()
        ->and(fa_audit('BSF_STAFF_ACCOUNT_SUSPENDED')->actor_role->value)->toBe('BLOOD_BANK_ADMINISTRATOR');

    Livewire::test(ViewFacilityAccount::class, ['record' => $colleague->profile_id])
        ->callAction($action('reactivateStaffAccess'), ['reason' => ''])
        ->assertHasNoActionErrors();

    Livewire::test(ViewFacilityAccount::class, ['record' => $colleague->profile_id])
        ->mountAction($action('changeStaffRole'))
        ->assertSchemaComponentHidden('bsf_verified_id', 'mountedActionSchema0')
        ->fillForm(['role' => 'ADMINISTRATOR'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($colleague->bsfStaffAccount->fresh()->suspended)->toBeFalse()
        ->and($colleague->bsfStaffAccount->fresh()->role)->toBe('ADMINISTRATOR')
        ->and(fa_audit('BSF_STAFF_ROLE_CHANGED')->actor_id)->toBe($admin->id);
});

it('shows a facility administrator their own Suspend disabled (R1.18, R3.3)', function (): void {
    $admin = fa_staff($this->bank, BsfStaffRole::Administrator);
    fa_signIn($admin, $this->bank);
    $action = TestAction::make('suspendStaffAccess')->schemaComponent('staff_access', schema: 'infolist');

    Livewire::test(ViewFacilityAccount::class, ['record' => $admin->profile_id])
        ->assertActionVisible($action)
        ->assertActionDisabled($action);

    expect($admin->bsfStaffAccount->fresh()->suspended)->toBeFalse();
});

it('adds Donor access to someone with only a donor record, for a blood bank (R1.18)', function (): void {
    $recordOnly = fa_donorRecordOnly();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $recordOnly->profile_id])
        ->callAction('addAccess', ['kind' => 'donor'])
        ->assertHasNoActionErrors();

    expect($recordOnly->donorAccount()->exists())->toBeTrue();
});

it('lets a blood bank administrator add staff access at their own facility, and gives a station administrator no donor option (R1.18, R3.3)', function (): void {
    $donor = fa_donorWithAccount();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->callAction('addAccess', ['kind' => 'bsf_staff', 'bsf_role' => 'STAFF'])
        ->assertHasNoActionErrors();

    expect((int) $donor->bsfStaffAccount()->value('bsf_verified_id'))->toBe($this->bank->id);

    $stationStaff = fa_staff($this->station, BsfStaffRole::Staff);
    fa_signIn(fa_staff($this->station, BsfStaffRole::Administrator), $this->station);

    expect(array_keys(app(ManageableAccounts::class)->addAccessOptions(Filament::auth()->user(), $stationStaff)))->not->toContain('donor');
});

it('sends a password reset link to a donor from the facility page, audited with the facility role (R1.18, R1.21)', function (): void {
    $sent = new class implements AccountLinkSender
    {
        public array $links = [];

        public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
        {
            $this->links[] = $contact->contact;
        }
    };
    app()->instance(AccountLinkSender::class, $sent);

    $donor = fa_donorWithAccount();
    $contact = Contact::create(['contact' => 'donor.person@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $donor->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->callAction('sendLink', ['contact_id' => $contact->id])
        ->assertHasNoActionErrors();

    expect($sent->links)->toBe(['donor.person@example.com'])
        ->and(fa_audit('PASSWORD_RESET_REQUESTED')->actor_role->value)->toBe('BLOOD_BANK_STAFF');
});

it('adds a contact for a donor but never offers Revoke contact to a facility actor (R1.18, R1.12)', function (): void {
    $donor = fa_donorWithAccount();
    Contact::create(['contact' => 'has.one@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $donor->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);
    $contacts = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('contacts', schema: 'infolist');

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->assertActionVisible($contacts('addContact'))
        ->callAction($contacts('addContact'), ['new_contact' => 'second.contact@example.com'])
        ->assertHasNoActionErrors()
        ->assertDontSee('Revoke');

    expect($donor->contacts()->pluck('contact')->all())->toContain('second.contact@example.com')
        ->and(fa_audit('CONTACT_CLAIMED')->actor_role->value)->toBe('BLOOD_BANK_ADMINISTRATOR');
});

it('lists the people who hold an account, and leaves a donor with none to the Donors group, for a blood bank (R1.18, R4.4)', function (): void {
    $walkIn = fa_noAccountDonor();
    $holder = fa_donorWithAccount();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    expect(fa_listedPeople())->toContain($holder->profile_id)->not->toContain($walkIn->id);

    Livewire::test(ViewFacilityAccount::class, ['record' => $walkIn->id])->assertNotFound();
});

it('starts the facility wizard with the donor picked from Register account (R1.16, R1.18)', function (): void {
    $walkIn = fa_noAccountDonor();
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    Livewire::withQueryParams(['profile' => $walkIn->id])
        ->test(RegisterAccount::class)
        ->assertSet('data.profile_id', $walkIn->id);
});

it('keeps the list and the reach rule in step for the people it lists (R1.18)', function (): void {
    $people = [fa_donorWithAccount()->profile, Profile::factory()->create()];

    foreach ([
        [fa_staff($this->bank, BsfStaffRole::Staff), $this->bank],
        [fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank],
        [fa_staff($this->station, BsfStaffRole::Administrator), $this->station],
    ] as [$actor, $facility]) {
        fa_signIn($actor, $facility);
        $listed = fa_listedPeople();

        foreach ($people as $profile) {
            expect(in_array($profile->id, $listed, true))->toBe(app(ManageableAccounts::class)->canViewProfile($actor, $profile));
        }
    }
});

it('still tells a station administrator a typed person is blocked, without saying who or what they are (R1.16, R2.2)', function (): void {
    $station = $this->station;
    $blocked = fa_noAccountDonor();
    $blocked->update(['block_status' => 'BLOCKED', 'first_name' => 'Hidden', 'last_name' => 'Donor', 'sex' => 'FEMALE', 'birthdate' => '1991-01-01']);
    fa_signIn(fa_staff($station, BsfStaffRole::Administrator), $station);

    Livewire::test(RegisterAccount::class)
        ->fillForm(['last_name' => 'Donor', 'first_name' => 'Hidden', 'middle_name' => '', 'suffix' => null, 'sex' => 'FEMALE', 'birthdate' => '1991-01-01', 'contact' => 'hidden.donor@example.com', 'access' => ['bsf_staff' => true], 'bsf_verified_id' => $station->id, 'bsf_role' => 'STAFF'])
        ->goToWizardStep(2)
        ->assertNotified("This person's profile is blocked");
});

it('does not let a blood bank administrator block someone who holds App Administrator access, or plain staff block anyone (R2.2)', function (): void {
    $holder = User::factory()->withAppAdmin()->create();
    DonorAccount::factory()->create(['user_id' => $holder->id]);
    $donor = fa_donorWithAccount();

    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);
    Livewire::test(ViewFacilityAccount::class, ['record' => $holder->profile_id])->assertActionHidden('blockProfile');

    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);
    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])->assertActionHidden('blockProfile');
});

it('links a donor\'s details to their donor page, and offers it for no one who is not a donor (R1.18, R4.4)', function (): void {
    $donor = fa_donorRecordOnly();
    $colleague = fa_staff($this->bank, BsfStaffRole::Staff);
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Administrator), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])->assertActionVisible('donorPage');
    Livewire::test(ViewFacilityAccount::class, ['record' => $colleague->profile_id])->assertActionHidden('donorPage');
});

it('offers a person with only a mobile number no password reset link, with the reason, and sends none (R1.9, R1.21)', function (): void {
    $sent = new class implements AccountLinkSender
    {
        public array $links = [];

        public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
        {
            $this->links[] = $contact->contact;
        }
    };
    app()->instance(AccountLinkSender::class, $sent);

    $donor = fa_donorWithAccount();
    $phone = Contact::create(['contact' => '+639123456789', 'kind' => 'PHONE_NUMBER', 'claiming_user_id' => $donor->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->assertActionDisabled('sendLink')
        ->callAction('sendLink', ['contact_id' => $phone->id]);

    expect($sent->links)->toBeEmpty()->and(AccountToken::query()->count())->toBe(0);
});

it('offers only the email of a person who has both, and refuses the mobile number (R1.9, R1.21)', function (): void {
    $sent = new class implements AccountLinkSender
    {
        public array $links = [];

        public function send(User $user, Contact $contact, string $url, CarbonInterface $expiresAt): void
        {
            $this->links[] = $contact->contact;
        }
    };
    app()->instance(AccountLinkSender::class, $sent);

    $donor = fa_donorWithAccount();
    $phone = Contact::create(['contact' => '+639123456789', 'kind' => 'PHONE_NUMBER', 'claiming_user_id' => $donor->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);
    $email = Contact::create(['contact' => 'donor.both@example.com', 'kind' => 'EMAIL', 'claiming_user_id' => $donor->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]);
    fa_signIn(fa_staff($this->bank, BsfStaffRole::Staff), $this->bank);

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->assertActionEnabled('sendLink')
        ->callAction('sendLink', ['contact_id' => $phone->id]);

    expect($sent->links)->toBeEmpty();

    Livewire::test(ViewFacilityAccount::class, ['record' => $donor->profile_id])
        ->callAction('sendLink', ['contact_id' => $email->id])
        ->assertHasNoActionErrors();

    expect($sent->links)->toBe(['donor.both@example.com']);
});
