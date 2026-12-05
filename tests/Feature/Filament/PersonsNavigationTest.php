<?php

use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Filament\Facility\Resources\Accounts\FacilityAccountResource;
use App\Filament\Facility\Resources\Accounts\Pages\ListFacilityAccounts;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Filament\Resources\Users\Accounts\Pages\ListAccounts;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\Contact;
use App\Models\Donor;
use App\Models\Profile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * R1.18: the list of people is a sidebar group of two items, Users and (for those who reach blocked
 * people) Blocked. The other queues are tabs on the Users page, with a "!" on No contact while anyone
 * is in it.
 */
beforeEach(function (): void {
    $this->bank = BsfVerified::factory()->create(['kind' => BsfKind::BloodBank->value, 'status' => BsfStatus::Active->value])->fresh();
    $this->station = BsfVerified::factory()->create(['kind' => BsfKind::BloodStation->value, 'status' => BsfStatus::Active->value])->fresh();
});

function pn_staff(BsfVerified $facility, BsfStaffRole $role): User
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

function pn_signInToFacility(User $user, BsfVerified $facility): void
{
    Auth::guard('facility')->login($user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($facility);
}

/** @return list<string> */
function pn_labels(string $resource): array
{
    return array_map(fn ($item): string => $item->getLabel(), $resource::getNavigationItems());
}

it('gives the app admin Users and Blocked, in one Users group (R1.18)', function (): void {
    test()->actingAs(User::factory()->withAppAdmin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $items = AccountResource::getNavigationItems();

    expect(pn_labels(AccountResource::class))->toBe(['Users', 'Blocked'])
        ->and(collect($items)->map(fn ($item) => $item->getGroup())->unique()->all())->toBe(['Users'])
        ->and($items[1]->getUrl())->toContain('tab=blocked');
});

it('gives a blood bank Users, and Blocked only for its administrator (R1.18, R2.2)', function (): void {
    pn_signInToFacility(pn_staff($this->bank, BsfStaffRole::Staff), $this->bank);
    expect(pn_labels(FacilityAccountResource::class))->toBe(['Users']);

    pn_signInToFacility(pn_staff($this->bank, BsfStaffRole::Administrator), $this->bank);
    expect(pn_labels(FacilityAccountResource::class))->toBe(['Users', 'Blocked']);
});

it('gives a blood station administrator Users and Blocked, and station staff nothing (R1.18, R4.4)', function (): void {
    pn_signInToFacility(pn_staff($this->station, BsfStaffRole::Administrator), $this->station);
    expect(pn_labels(FacilityAccountResource::class))->toBe(['Users', 'Blocked']);

    pn_signInToFacility(pn_staff($this->station, BsfStaffRole::Staff), $this->station);
    expect(pn_labels(FacilityAccountResource::class))->toBe([]);
});

it('marks Users with a "!" while anyone is in No contact, and no other item (R1.18, R1.21)', function (): void {
    $admin = User::factory()->withAppAdmin()->create();

    // Everyone who exists so far (the facilities made in beforeEach have users too) has a contact.
    User::query()->whereDoesntHave('contacts')->get()->each(fn (User $user) => Contact::create(['contact' => "user{$user->id}@example.com", 'kind' => 'EMAIL', 'claiming_user_id' => $user->id, 'user_claimed_at' => now(), 'verified_at' => now(), 'created_at' => now()]));
    test()->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $badges = fn (): array => collect(AccountResource::getNavigationItems())->mapWithKeys(fn ($item): array => [$item->getLabel() => $item->getBadge()])->all();

    expect($badges())->toBe(['Users' => null, 'Blocked' => null]);

    User::factory()->create();

    expect($badges()['Users'])->toBe('!')
        ->and(collect($badges())->except('Users')->filter()->all())->toBe([]);
});
it('narrows a blood bank administrator\'s list to their own facility\'s staff on the Staff queue (R1.18)', function (): void {
    $admin = pn_staff($this->bank, BsfStaffRole::Administrator);
    $colleague = pn_staff($this->bank, BsfStaffRole::Staff);
    $donor = User::factory()->create();
    Donor::factory()->create(['profile_id' => $donor->profile_id]);
    $walkIn = Profile::factory()->create();
    Donor::factory()->create(['profile_id' => $walkIn->id]);
    pn_signInToFacility($admin, $this->bank);

    Livewire::test(ListFacilityAccounts::class)
        ->set('activeTab', 'staff')
        ->assertCanSeeTableRecords([$colleague->profile])
        ->assertCanNotSeeTableRecords([$donor->profile, $walkIn])
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$colleague->profile, $donor->profile])
        // A donor with no account is under Donors, not in the Users list.
        ->assertCanNotSeeTableRecords([$walkIn]);
});

it('acts on facility access only in the facility panel, even for an app admin, and on app admin access in the admin panel (R1.18)', function (): void {
    $user = User::factory()->withAppAdmin()->create(['password' => bcrypt('password')]);
    BsfStaffAccount::factory()->create(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'bsf_verified_id' => $this->bank->id, 'role' => BsfStaffRole::Administrator->value, 'suspended' => false, 'created_at' => now(), 'updated_at' => now()]);
    $user = $user->fresh();

    pn_signInToFacility($user, $this->bank);
    expect(pn_labels(FacilityAccountResource::class))->toBe(['Users', 'Blocked']);

    Auth::guard('facility')->logout();
    Auth::shouldUse('web');
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    expect(pn_labels(AccountResource::class))->toBe(['Users', 'Blocked']);
});

it('puts the queues on the Users page as tabs, per actor, and leaves Blocked to its own sidebar item (R1.18)', function (): void {
    $queues = fn (string $page): array => array_keys(Livewire::test($page)->instance()->getCachedTabs());

    test()->actingAs(User::factory()->withAppAdmin()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    expect($queues(ListAccounts::class))->toBe(['all', 'all_staff', 'pending', 'no_contact', 'suspended', 'blocked']);

    pn_signInToFacility(pn_staff($this->bank, BsfStaffRole::Administrator), $this->bank);
    expect($queues(ListFacilityAccounts::class))->toBe(['all', 'staff', 'pending', 'no_contact', 'blocked']);

    // The bar is shown for the queues, and not on the Blocked item's own page.
    $bar = fn (?string $tab) => Livewire::withQueryParams($tab ? ['tab' => $tab] : [])->test(ListFacilityAccounts::class)->instance()->getTabsContentComponent();

    expect($bar(null)->isHidden())->toBeFalse()
        ->and($bar('blocked')->isHidden())->toBeTrue();
});
