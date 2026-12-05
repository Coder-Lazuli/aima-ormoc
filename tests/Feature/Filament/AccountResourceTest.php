<?php

use App\Actions\UpdateDonorAccountStatusAction;
use App\Enums\AccountRole;
use App\Enums\BsfKind;
use App\Enums\BsfStatus;
use App\Enums\DonorAccountStatus;
use App\Filament\Resources\Users\Accounts\AccountActions;
use App\Filament\Resources\Users\Accounts\Pages\CreateAccount;
use App\Filament\Resources\Users\Accounts\Pages\ListAccounts;
use App\Filament\Resources\Users\Accounts\Pages\ViewAccount;
use App\Jobs\DeliverNotificationContact;
use App\Models\AppAdminAccount;
use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Models\Profile;
use App\Models\User;
use App\Support\AccountPresenter;
use Database\Seeders\AuditActionTypeSeeder;
use Database\Seeders\NotificationTypeSeeder;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Tabs;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;

beforeEach(function (): void {

    (new AuditActionTypeSeeder)->run();
    (new NotificationTypeSeeder)->run();

    $admin = makeAccountUser('Admin', isAdminAccountOwner: true);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});
function makeAccountUser(string $name, bool $isAdminAccountOwner = false, ?string $donorStatus = null, bool $isBsfStaff = false): User
{
    $profile = Profile::factory()->create([
        'first_name' => $name,
        'last_name' => 'Test',
    ]);

    $user = User::factory()->create([
        'profile_id' => $profile->id,
        'password' => bcrypt('password'),
        'status' => 'VERIFIED',
        'verified_at' => now(),
    ]);

    Contact::create([
        'contact' => strtolower($name).'_'.$user->id.'@example.com',
        'kind' => 'EMAIL',
        'claiming_user_id' => $user->id,
        'user_claimed_at' => now(),
        'verified_at' => now(),
        'created_at' => now(),
    ]);

    if ($isAdminAccountOwner) {
        // UserFactory no longer promotes every user to admin, so this fixture
        // asks for one explicitly. created_by/updated_by are self-referencing.
        $adminId = (string) Str::uuid();

        AppAdminAccount::create([
            'id' => $adminId,
            'user_id' => $user->id,
            'created_by' => $adminId,
            'updated_by' => $adminId,
        ]);
    }

    if ($isBsfStaff) {
        // The kind is pinned rather than left to BsfVerifiedFactory, which picks
        // BLOOD_BANK or BLOOD_STATION at random — and typesFor() branches on it,
        // so an unpinned facility made this file pass or fail at random.
        $tenant = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value]);

        BsfStaffAccount::factory()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'bsf_verified_id' => $tenant->getKey(),
            'role' => 'STAFF',
        ]);
    }

    if ($donorStatus !== null) {
        DonorAccount::factory()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'active_status' => $donorStatus,
            'created_at' => now(),
        ]);
    }

    return $user;
}

function viewAccount(User $user): Testable
{
    return Livewire::test(ViewAccount::class, ['record' => $user->profile_id]);
}

function donorAction(string $name): TestAction
{
    return TestAction::make($name)->schemaComponent('donor_access', schema: 'infolist');
}

it('uses the person name as the account page heading', function (): void {
    $user = makeAccountUser('Manuel');

    expect(viewAccount($user)->instance()->getTitle())->toBe('MANUEL TEST');
});

it('keeps Edit profile visible and puts the other account header actions in a kebab menu', function (): void {
    $user = makeAccountUser('Manuel');

    $page = viewAccount($user)
        ->assertActionVisible('sendLink')
        ->assertActionVisible('blockProfile')
        ->assertActionVisible('auditTrail')
        ->assertActionHidden('unblockProfile')
        ->assertActionHidden('registerAccount');
    $actions = $page->instance()->getCachedHeaderActions();

    expect(collect($actions)->filter(fn ($action): bool => $action instanceof Action)->map->getName()->values()->all())
        ->toBe(['editProfile']);
    expect($actions[1])->toBeInstanceOf(ActionGroup::class);
    expect($actions[1]->getLabel())->toBe('More actions');
    expect($actions[1]->isIconButton())->toBeTrue();
    expect($actions[1]->getIcon())->toBe(Heroicon::EllipsisVertical);
    expect(array_keys($actions[1]->getFlatActions()))
        ->toContain('addAccess', 'sendLink', 'blockProfile', 'unblockProfile', 'auditTrail', 'registerAccount');
});

it('shows a person summary beside native details contacts and access tabs', function (): void {
    $user = makeAccountUser('Manuel');

    $page = viewAccount($user)
        ->assertSeeHtml('data-person-card')
        ->assertSee('MANUEL TEST')
        ->assertSee('Member since')
        ->assertSee('Age')
        ->assertDontSeeHtml('rounded-full')
        ->assertDontSeeHtml('bg-amber-500/10');
    $tabs = $page->instance()->getSchema('infolist')->getComponent('personTabs');

    expect($tabs)->toBeInstanceOf(Tabs::class);
    expect($tabs->getExtraAttributes()['class'])
        ->toContain('[&>.fi-tabs]:mx-0!', '[&>.fi-tabs]:w-fit', '[&>.fi-tabs]:ring-0!', '[&>.fi-tabs]:border-0', '[&>.fi-tabs]:p-0!', '[&>.fi-sc-tabs-tab]:border-t');
    expect(collect($tabs->getChildSchema()->getComponents())->map->getLabel()->all())
        ->toBe(['Details', 'Contacts', 'Access']);

    $details = $tabs->getChildSchema()->getComponents()[0]->getChildSchema()->getComponents()[0];

    expect($details->getColumns('default'))->toBe(1)
        ->and($details->getColumns('sm'))->toBe(2);
    expect(collect($details->getChildSchema()->getComponents())->map->getName()->all())
        ->toBe(['sex', 'birthdate', 'verified_at', 'created_at', 'address']);

    foreach (['sex', 'birthdate', 'address', 'verified_at', 'created_at'] as $name) {
        expect($page->instance()->getSchema('infolist')->getComponent($name))->toBeInstanceOf(TextEntry::class);
    }
});

it('handles missing person dates and escapes the summary name', function (): void {
    $user = makeAccountUser('Manuel');
    $user->profile->update(['first_name' => '<script>privateName</script>', 'birthdate' => null]);
    $user->update(['verified_at' => null]);

    viewAccount($user)
        ->assertSee('<SCRIPT>PRIVATENAME</SCRIPT> TEST')
        ->assertDontSeeHtml('<SCRIPT>PRIVATENAME</SCRIPT>')
        ->assertSee('Not provided')
        ->assertSee('Not verified');
});

it('shows contact cards with their kind and verification state and an add action', function (): void {
    $user = makeAccountUser('Manuel');
    Contact::factory()->phoneNumber()->claimedBy($user->id)->create([
        'contact' => '+639171234567',
        'verified_at' => null,
    ]);

    $page = viewAccount($user)
        ->assertSeeHtml('data-contact-row')
        ->assertSee('Manage contact information for communication and account security.')
        ->assertSeeInOrder(['Email', $user->contacts()->first()->contact, 'Verified', 'Phone number', '+639171234567', 'Unverified'])
        ->assertActionExists(TestAction::make('addContact')->schemaComponent('contacts', schema: 'infolist'));

    $rows = array_values($page->instance()->getSchema('infolist')->getComponentByStatePath('contact_rows')->getItems());

    foreach ([Heroicon::OutlinedEnvelope, Heroicon::OutlinedPhone] as $index => $icon) {
        $entry = $rows[$index]->getComponents()[0]->getChildSchema()?->getComponents()[0] ?? null;

        expect($entry)->toBeInstanceOf(TextEntry::class);
        expect($entry->getIcon($entry->getState()))->toBe($icon);
    }
});

it('keeps contact actions available with an empty contact list', function (): void {
    $user = makeAccountUser('Manuel');
    $user->contacts()->delete();

    viewAccount($user)
        ->assertSee('No contacts')
        ->assertDontSeeHtml('data-contact-row')
        ->assertActionEnabled(TestAction::make('addContact')->schemaComponent('contacts', schema: 'infolist'))
        ->assertActionDoesNotExist(TestAction::make('verifyContact')->schemaComponent('contacts', schema: 'infolist'));
});

it('places Add in the contacts heading and scopes each row menu to its own contact', function (): void {
    $user = makeAccountUser('RowMenu');
    $verified = $user->contacts()->first();
    $unverified = Contact::factory()->claimedBy($user->id)->create(['verified_at' => null]);
    $rowAction = fn (string $name, Contact $contact): TestAction => TestAction::make($name)
        ->schemaComponent('contacts.contact_rows.'.$contact->id.'.contactActions', schema: 'infolist');

    $page = viewAccount($user);
    $page->assertSeeInOrder(['Contacts', 'Add', $verified->contact])
        ->assertActionDisabledWithReason($rowAction('verifyContact', $verified))
        ->assertActionDisabledWithReason($rowAction('replaceContact', $verified))
        ->assertActionEnabled($rowAction('verifyContact', $unverified))
        ->assertActionEnabled($rowAction('replaceContact', $unverified))
        ->mountAction($rowAction('replaceContact', $unverified))
        ->assertSchemaComponentDoesNotExist('contact_id', 'mountedActionSchema0')
        ->assertSee($unverified->contact)
        ->setActionData(['contact_id' => $verified->id, 'new_contact' => 'row-replacement@example.com'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($verified->fresh()->claiming_user_id)->toBe($user->id);
    expect($unverified->fresh()->claiming_user_id)->toBeNull();
    expect($user->contacts()->pluck('contact')->all())->toContain('row-replacement@example.com');
});

it('renders the accounts list with one badge per access and a state badge (R1.18)', function (): void {
    makeAccountUser('Donor', donorStatus: 'ACTIVE');
    makeAccountUser('Staff', isBsfStaff: true);

    Livewire::test(ListAccounts::class)
        ->assertOk()
        ->assertTableColumnExists('contact')
        ->assertTableColumnExists('access')
        ->assertTableColumnExists('state')
        ->assertSee('Donor')
        ->assertSee('BSF Staff')
        ->assertSee('Active');
});

it('leaves suspended accesses out of the list, marks a deactivated donor, and keeps the facility out of the badge (R1.18)', function (): void {
    $suspended = makeAccountUser('Susp', donorStatus: DonorAccountStatus::Suspended->value);
    $deactivated = makeAccountUser('Deact', donorStatus: DonorAccountStatus::Deactivated->value);
    $staff = makeAccountUser('Staff', isBsfStaff: true);
    $staff->bsfStaffAccount->update(['suspended' => true]);

    $mixed = makeAccountUser('Mixed', donorStatus: DonorAccountStatus::Active->value, isBsfStaff: true);
    $mixed->bsfStaffAccount->update(['suspended' => true]);

    expect(AccountPresenter::accessBadges($suspended->fresh()))->toBe([])
        ->and(AccountPresenter::accessBadges($deactivated->fresh()))->toBe(['Donor · deactivated'])
        ->and(AccountPresenter::accessBadges($staff->fresh()))->toBe([])
        ->and(AccountPresenter::accessBadges($mixed->fresh()))->toBe(['Donor'])
        ->and(AccountPresenter::accessColor('Donor'))->toBe(AccountPresenter::stateColor('Active'))
        ->and(AccountPresenter::accessColor('Donor · deactivated'))->toBe('gray');
});

it('orders the list newest registration first by default and sorts by name (R1.18)', function (): void {
    $old = makeAccountUser('Older');
    $old->forceFill(['created_at' => now()->subDays(5)])->save();
    $new = makeAccountUser('Newer');

    Livewire::test(ListAccounts::class)
        ->assertCanSeeTableRecords([$new->profile, $old->profile], inOrder: true)
        ->sortTable('name')
        ->assertOk();
});

it('narrows the list to each queue, and keeps blocked people out of all but Blocked (R1.18, R1.21, R2.2)', function (): void {
    $pending = makeAccountUser('Pending');
    $pending->forceFill(['activation_pending' => true])->save();
    $pending->contacts()->update(['verified_at' => null]);
    $noContact = makeAccountUser('Nobody');
    $noContact->contacts()->delete();
    $plain = makeAccountUser('Plain');
    $blocked = makeAccountUser('Blocked');
    $blocked->profile->update(['block_status' => 'BLOCKED']);
    $noAccount = noAccountPerson();

    Livewire::test(ListAccounts::class)
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$pending->profile, $noContact->profile, $plain->profile])
        ->assertCanNotSeeTableRecords([$noAccount])
        ->assertCanNotSeeTableRecords([$blocked->profile])
        ->set('activeTab', 'pending')
        ->assertCanSeeTableRecords([$pending->profile])
        ->assertCanNotSeeTableRecords([$plain->profile, $noContact->profile, $noAccount])
        ->set('activeTab', 'no_contact')
        ->assertCanSeeTableRecords([$noContact->profile])
        ->assertCanNotSeeTableRecords([$plain->profile, $pending->profile, $noAccount])
        ->set('activeTab', 'blocked')
        ->assertCanSeeTableRecords([$blocked->profile])
        ->assertCanNotSeeTableRecords([$plain->profile, $pending->profile, $noAccount]);
});

it('lists on All Staff everyone who works at any facility, suspended staff included, with the facility in place of the contact (R1.18)', function (): void {
    $staff = makeAccountUser('Working', isBsfStaff: true);
    $suspended = makeAccountUser('Suspendedstaff', isBsfStaff: true);
    $suspended->bsfStaffAccount->update(['suspended' => true]);
    $donor = makeAccountUser('Justdonor', donorStatus: DonorAccountStatus::Active->value);
    $blocked = makeAccountUser('Blockedstaff', isBsfStaff: true);
    $blocked->profile->update(['block_status' => 'BLOCKED']);

    Livewire::test(ListAccounts::class)
        ->set('activeTab', 'all_staff')
        ->assertCanSeeTableRecords([$staff->profile, $suspended->profile])
        ->assertCanNotSeeTableRecords([$donor->profile, $blocked->profile])
        ->assertTableColumnVisible('facility')
        ->assertTableColumnHidden('contact')
        ->assertTableColumnStateSet('facility', $staff->bsfStaffAccount->bsfVerified->display_name, $staff->profile)
        ->set('activeTab', 'all')
        ->assertTableColumnHidden('facility')
        ->assertTableColumnVisible('contact');
});
it('names the five states in order of priority (R1.21)', function (): void {
    $active = makeAccountUser('Active');
    $awaiting = makeAccountUser('Awaiting');
    $awaiting->forceFill(['activation_pending' => true])->save();
    $notVerified = makeAccountUser('Unproven');
    $notVerified->contacts()->update(['verified_at' => null]);
    $noContact = makeAccountUser('Nobody');
    $noContact->contacts()->delete();
    $blocked = makeAccountUser('Blocked');
    $blocked->profile->update(['block_status' => 'BLOCKED']);

    $suspended = makeAccountUser('Suspended', donorStatus: DonorAccountStatus::Suspended->value);
    $partly = makeAccountUser('Partly', donorStatus: DonorAccountStatus::Active->value, isBsfStaff: true);
    $partly->bsfStaffAccount->update(['suspended' => true]);

    $state = fn (User $user): string => AccountPresenter::stateLabel(User::query()->with(['profile', 'contacts'])->find($user->id));

    expect($state($active))->toBe('Active')
        ->and($state($awaiting))->toBe('Pending')
        ->and($state($notVerified))->toBe('Contact not verified')
        ->and($state($noContact))->toBe('No contact')
        ->and($state($blocked))->toBe('Blocked')
        // Suspended only when every access is; one usable access keeps the account's own state.
        ->and($state($suspended))->toBe('Suspended')
        ->and($state($partly))->toBe('Active');
});
it('shows access state actions with visible text beside their icons', function (string $component, string $action, string $label, bool $suspended): void {
    $user = makeAccountUser('Accesslabels', isAdminAccountOwner: true, donorStatus: $suspended ? DonorAccountStatus::Suspended->value : DonorAccountStatus::Active->value, isBsfStaff: true);
    $user->appAdminAccount->update(['suspended' => $suspended]);
    $user->bsfStaffAccount->update(['suspended' => $suspended]);
    $accessAction = TestAction::make($action)->schemaComponent($component, schema: 'infolist');

    viewAccount($user)
        ->assertActionVisible($accessAction)
        ->assertActionExists($accessAction, fn (Action $action): bool => str_contains(strip_tags($action->toHtml()), $label));
})->with([
    'suspend administrator' => ['app_admin_access', 'suspendAdminAccess', 'Suspend', false],
    'reactivate administrator' => ['app_admin_access', 'reactivateAdminAccess', 'Reactivate', true],
    'suspend staff' => ['staff_access', 'suspendStaffAccess', 'Suspend', false],
    'reactivate staff' => ['staff_access', 'reactivateStaffAccess', 'Reactivate', true],
    'suspend donor' => ['donor_access', 'suspendDonorAccess', 'Suspend', false],
    'reactivate donor' => ['donor_access', 'reactivateDonorAccess', 'Reactivate', true],
]);

it('suspends an active donor from the details page with a reason and audits it (R1.18, R2.1)', function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    $donor = makeAccountUser('Donor', donorStatus: DonorAccountStatus::Active->value);

    viewAccount($donor)
        ->callAction(donorAction('suspendDonorAccess'), ['reason' => 'Misuse reported'])
        ->assertHasNoActionErrors();

    expect($donor->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Suspended);

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'DONOR_ACCOUNT_SUSPENDED'))->firstOrFail();
    $notification = Notification::query()->firstOrFail();

    expect($audit->subject_id)->toBe($donor->id)
        ->and($audit->details['reason'])->toBe('Misuse reported')
        ->and($audit->details['from'])->toBe('ACTIVE')
        ->and($audit->details['to'])->toBe('SUSPENDED')
        ->and($notification->type()->firstOrFail()->code)->toBe('DONOR_ACCOUNT_SUSPENDED')
        ->and(NotificationAudience::query()->firstOrFail()->user_id)->toBe($donor->id)
        ->and(NotificationAudience::query()->firstOrFail()->role)->toBe(AccountRole::Donor);
});

it('requires a reason to suspend or reactivate a donor (R1.18)', function (): void {
    $donor = makeAccountUser('Donor', donorStatus: DonorAccountStatus::Active->value);

    viewAccount($donor)
        ->callAction(donorAction('suspendDonorAccess'), ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    expect($donor->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active);
});

it('reactivates a suspended donor from the details page and audits it (R1.18, R2.1)', function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    $donor = makeAccountUser('Donor', donorStatus: DonorAccountStatus::Suspended->value);

    viewAccount($donor)
        ->callAction(donorAction('reactivateDonorAccess'), ['reason' => 'Resolved'])
        ->assertHasNoActionErrors();

    expect($donor->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active);

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'DONOR_ACCOUNT_REACTIVATED'))->firstOrFail();

    expect($audit->details['from'])->toBe('SUSPENDED')
        ->and($audit->details['reason'])->toBe('Resolved')
        ->and(Notification::query()->firstOrFail()->type()->firstOrFail()->code)->toBe('DONOR_ACCOUNT_REACTIVATED');
});

it('lets an admin reactivate a donor who deactivated themselves, with a reason (R2.1, R1.18)', function (): void {
    Queue::fake([DeliverNotificationContact::class]);
    $donor = makeAccountUser('Donor', donorStatus: DonorAccountStatus::Deactivated->value);

    viewAccount($donor)
        ->assertActionVisible(donorAction('reactivateDonorAccess'))
        ->assertActionHidden(donorAction('suspendDonorAccess'))
        ->callAction(donorAction('reactivateDonorAccess'), ['reason' => 'Asked in person']);

    expect($donor->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active);
});

it('does not notify for a status change initiated by a suspended app admin', function (): void {
    $donor = makeAccountUser('Donor', donorStatus: DonorAccountStatus::Active->value);
    auth()->user()->appAdminAccount->update(['suspended' => true]);

    app(UpdateDonorAccountStatusAction::class)->handle(
        $donor->donorAccount,
        DonorAccountStatus::Suspended,
    );

    expect($donor->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Suspended)
        ->and(Notification::query()->count())->toBe(0);
});

it('shows no donor actions on a person without a donor account (R1.18)', function (): void {
    $staff = makeAccountUser('Staff', isBsfStaff: true);

    viewAccount($staff)->assertSchemaComponentHidden('donor_access', schema: 'infolist');
});

it('suspends and reactivates BSF staff access on its own, leaving other access alone (R1.18, R3.3)', function (): void {
    $user = makeAccountUser('Both', donorStatus: DonorAccountStatus::Active->value, isBsfStaff: true);
    $staffAction = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('staff_access', schema: 'infolist');

    viewAccount($user)
        ->callAction($staffAction('suspendStaffAccess'), ['reason' => ''])
        ->assertHasNoActionErrors();

    expect($user->bsfStaffAccount->fresh()->suspended)->toBeTrue()
        ->and($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Active);

    viewAccount($user)->callAction($staffAction('reactivateStaffAccess'), ['reason' => '']);

    expect($user->bsfStaffAccount->fresh()->suspended)->toBeFalse();
});

it('lets an app admin change the facility and the role from the details page (R1.18)', function (): void {
    $user = makeAccountUser('Mover', isBsfStaff: true);
    $other = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $action = TestAction::make('changeStaffRole')->schemaComponent('staff_access', schema: 'infolist');

    // Another administrator stays behind, so the move is allowed.
    $account = $user->bsfStaffAccount;
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => User::factory()->create()->id, 'bsf_verified_id' => $account->bsf_verified_id, 'role' => 'ADMINISTRATOR', 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);

    viewAccount($user)
        ->mountAction($action)
        ->assertSchemaComponentExists('bsf_verified_id', 'mountedActionSchema0')
        ->fillForm(['bsf_verified_id' => $other->id, 'role' => 'ADMINISTRATOR'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($account->fresh()->bsf_verified_id)->toBe($other->id)
        ->and($account->fresh()->role)->toBe('ADMINISTRATOR');
});

it('shows a small +n after the contact when a person claims more than one (R1.18)', function (): void {
    $user = makeAccountUser('Many');

    Livewire::test(ListAccounts::class)->assertDontSee('more contact');

    foreach (['second@example.com', '+639171234567'] as $extra) {
        Contact::create(['contact' => $extra, 'kind' => str_contains($extra, '@') ? 'EMAIL' : 'PHONE_NUMBER', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'created_at' => now()]);
    }

    Livewire::test(ListAccounts::class)
        ->assertSee('+2')
        ->assertSeeHtml('2 more contacts');

    $user->contacts()->where('contact', 'second@example.com')->delete();

    Livewire::test(ListAccounts::class)->assertSeeHtml('1 more contact"');
});

it('gives account actions the person\'s account, and offers them to nobody who has none (R1.18)', function (): void {
    $user = makeAccountUser('Has account');
    $noAccount = Profile::factory()->create();

    expect(AccountActions::sendLink()->record($user->profile)->getRecord())->toBeInstanceOf(User::class)
        ->and(AccountActions::sendLink()->record($user->profile)->getRecord()->is($user))->toBeTrue()
        ->and(AccountActions::sendLink()->record($noAccount)->isVisible())->toBeFalse();
});

function noAccountPerson(string $name = 'Walkin'): Profile
{
    $profile = Profile::factory()->create(['first_name' => $name, 'last_name' => 'Donor']);
    Donor::factory()->create(['profile_id' => $profile->id]);

    return $profile;
}

it('does not open a person with no account to an app admin (R1.18)', function (): void {
    $walkIn = noAccountPerson();

    Livewire::test(ViewAccount::class, ['record' => $walkIn->id])->assertNotFound();
});

it('names a person with no account No account, and an app admin does not reach them (R1.18, R1.21)', function (): void {
    $walkIn = noAccountPerson();
    $holder = makeAccountUser('Holder');

    expect(AccountPresenter::personState($walkIn))->toBe('No account')
        ->and(AccountPresenter::personState($holder->profile->fresh()))->toBe('Active');

    Livewire::test(ListAccounts::class)
        ->assertCanSeeTableRecords([$holder->profile])
        ->assertCanNotSeeTableRecords([$walkIn]);
});

it('shows a blocked person as Blocked, whether or not they have an account (R2.2)', function (): void {
    $walkIn = noAccountPerson();
    $walkIn->update(['block_status' => 'BLOCKED']);

    expect(AccountPresenter::personState($walkIn->fresh()))->toBe('Blocked');
});

it('blocks a person with an account, suspending the account, and leaves it suspended on unblock (R2.2)', function (): void {
    $holder = makeAccountUser('Cascade', donorStatus: DonorAccountStatus::Active->value, isBsfStaff: true);

    Livewire::test(ViewAccount::class, ['record' => $holder->profile_id])->callAction('blockProfile')->assertHasNoActionErrors();

    expect($holder->profile->fresh()->block_status->value)->toBe('BLOCKED')
        ->and($holder->bsfStaffAccount->fresh()->suspended)->toBeTrue()
        ->and($holder->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Suspended);

    Livewire::test(ViewAccount::class, ['record' => $holder->profile_id])->callAction('unblockProfile');

    expect($holder->profile->fresh()->block_status->value)->toBe('ACTIVE')
        ->and($holder->bsfStaffAccount->fresh()->suspended)->toBeTrue();
});

it('does not start the app admin\'s wizard on a person with no account, and hides Register account from them (R1.16, R1.18)', function (): void {
    $walkIn = noAccountPerson();
    $holder = makeAccountUser('Already');

    Livewire::test(ViewAccount::class, ['record' => $holder->profile_id])->assertActionHidden('registerAccount');

    foreach ([$walkIn->id, $holder->profile_id] as $id) {
        Livewire::withQueryParams(['profile' => $id])
            ->test(CreateAccount::class)
            ->assertSet('data.profile_id', null);
    }
});
