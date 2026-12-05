<?php

use App\Enums\BsfKind;
use App\Filament\Facility\Pages\Tenancy\EditFacilityProfile;
use App\Filament\Facility\Resources\Batches\BatchResource;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\DonationAttempts\Pages\RecordDonationAttempt;
use App\Filament\Facility\Resources\Patients\Pages\ListPatients;
use App\Filament\Facility\Resources\Patients\PatientResource;
use App\Filament\Resources\BloodServiceFacilities\Verified\BsfVerifiedResource;
use App\Filament\Resources\Users\Accounts\AccountResource;
use App\Models\AppAdminAccount;
use App\Services\Search\PanelCatalog;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R8.3 (B171, drafted) — what the header search offers without asking the server: the panel's pages (by the words of its sidebar and
| menus) and the actions that make something. It is built for the signed-in person from what the sidebar and each action's own check
| allow, so it never offers what they could not open.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    (new AuditActionTypeSeeder)->run();
});

/** The catalog's entries for a facility staff member, as title => entry. */
function facilityCatalog(object $test, string $role, BsfKind $kind = BsfKind::BloodBank): array
{
    $bank = T::facility('Facility '.Str::random(8), $kind);
    $staff = T::staff(T::user(T::profile('Clerk', Str::random(8))), $bank, $role);
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $test->actingAs($staff->user, 'facility');
    Filament::setTenant($bank);

    return collect(PanelCatalog::facility()['entries'])->keyBy('title')->all();
}

it('offers a facility administrator the actions that make something, by the title the page uses, and the panel\'s pages (R8.3)', function (): void {
    $found = facilityCatalog($this, 'ADMINISTRATOR');

    expect($found['Add external units'])->toMatchArray(['group' => 'actions', 'url' => BloodUnitResource::getUrl('create')])
        ->and($found['Record blood request']['url'])->toBe(BloodRequestResource::getUrl('create'))
        // The batch page is not a resource's create page: it is allowed to whoever may open it, as the page itself checks.
        ->and($found['Create new batch']['url'])->toBe(BatchResource::getUrl('create'))
        ->and($found['Record donation attempt']['url'])->toBe(RecordDonationAttempt::getUrl())
        // A modal on a list opens by the address, which Filament reads.
        ->and($found['Add a patient']['url'])->toBe(PatientResource::getUrl('index', ['action' => 'add']))
        // The sidebar's words, its group beside the item; the pages the sidebar does not list; the account.
        ->and($found['Our Requests'])->toMatchArray(['group' => 'pages', 'subtitle' => 'Blood Requests'])
        ->and($found['Facility profile']['url'])->toBe(EditFacilityProfile::getUrl())
        ->and($found)->toHaveKeys(['Scarcity thresholds', 'Notifications'])
        ->and($found['Account settings']['url'])->toBe(Filament::getProfileUrl());
});

it('leaves out what the person may not do: plain staff have no people lists to add to, and a station records no donation (R8.3, R7.4)', function (): void {
    $staff = facilityCatalog($this, 'STAFF');

    expect($staff)->toHaveKey('Record blood request')
        ->and($staff)->not->toHaveKeys(['Add a patient', 'Add a physician', 'Add a person']);

    $station = facilityCatalog($this, 'ADMINISTRATOR', BsfKind::BloodStation);

    expect($station)->not->toHaveKey('Record donation attempt');
});

it('offers the app administrator their own actions and pages, and no facility\'s (R8.3)', function (): void {
    $user = T::user(T::profile('Head', 'Admin'));
    $id = (string) Str::uuid();
    AppAdminAccount::create(['id' => $id, 'user_id' => $user->id, 'created_by' => $id, 'updated_by' => $id]);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($user);

    $found = collect(PanelCatalog::admin()['entries'])->keyBy('title');

    expect($found['Add User']['url'])->toBe(AccountResource::getUrl('create'))
        ->and($found['Register facility']['url'])->toBe(BsfVerifiedResource::getUrl('create'))
        ->and($found['Account settings']['url'])->toBe(Filament::getProfileUrl())
        ->and($found->has('Add external units'))->toBeFalse();
});

it('draws the catalog into the header search box with an icon for each group (R8.3)', function (): void {
    facilityCatalog($this, 'ADMINISTRATOR');

    $html = view('filament.hooks.universal-search-bar')->render();

    expect($html)->toContain('data-icon="actions"')
        ->and($html)->toContain('data-icon="pages"')
        ->and($html)->toContain('Add external units');
});

it('opens the Add window of a people list from the address a result gives (R8.3)', function (): void {
    facilityCatalog($this, 'ADMINISTRATOR');

    // Filament reads the action to open from the address and opens it when the page has loaded.
    Livewire::withQueryParams(['action' => 'add'])->test(ListPatients::class)
        ->assertSet('defaultAction', 'add')
        ->call('mountAction', 'add', [], ['mountedFromUrl' => true])
        ->assertSet('mountedActions.0.name', 'add');
});
