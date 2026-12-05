<?php

use App\Actions\CreateUnverifiedFacilityAction;
use App\Actions\CreateVerifiedFacilityAction;
use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\BloodDrives\Pages\CreateBloodDrive;
use App\Filament\Resources\BloodServiceFacilities\Verified\Pages\CreateBsfVerified;
use App\Models\BloodDrive;
use App\Models\BsfVerified;
use App\Models\FormDraft;
use App\Services\Drafts\FormDrafts;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;
use Tests\Support\BsfVerifiedFixtures as F;

/*
| R8.4 (drafted, B183) — Create verified facility and Create blood drive have no Next, so the page keeps its draft by itself: the
| browser calls keepDraft() after 15 seconds, then every 30, while the form has changed (the script has no automated test). What the form lists is
| kept, not the logo or a tick; the form is filled in from it when it opens again, and it is deleted when the record is created.
*/

afterEach(function (): void {
    Carbon::setTestNow();
});

/** The app administrator, in the admin panel. */
function spAdmin(object $test): void
{
    F::actingAsAdmin($test);
}

/** A blood bank's administrator, in the facility panel, at a fixed time. */
function spFacility(object $test): BsfVerified
{
    Carbon::setTestNow(Carbon::create(2026, 10, 3, 9, 0, 0));
    T::seedReferenceData();

    $bank = T::facility('Host Bank');
    $staff = T::staff(T::user(T::profile('Host', 'Admin')), $bank, BsfStaffRole::Administrator->value);

    Auth::guard('facility')->login($staff->user);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($bank);

    return $bank;
}

function spDraft(string $scope, string $form): ?array
{
    $user = Filament::auth()->user() ?? Auth::user();

    return app(FormDrafts::class)->find($user, $scope, $form)?->data;
}

function spDrive(array $over = []): array
{
    return [
        'start' => '2026-10-20 08:00',
        'end' => '2026-10-20 18:00',
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
        'organization_partners' => ['Red Cross'],
        ...$over,
    ];
}

it('keeps the facility the administrator is registering, not the logo or the tick, and fills the form with it when it opens again (R8.4)', function (): void {
    spAdmin($this);

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form(['full_name' => 'Kananga Blood Bank', 'display_name' => 'Kananga BB', 'confirmed_distinct' => true]))
        ->call('keepDraft');

    $kept = spDraft('admin', 'create-verified-facility');

    expect($kept)->toMatchArray(['full_name' => 'Kananga Blood Bank', 'display_name' => 'Kananga BB', 'complete_address' => 'San Pablo Street, Ormoc City, Leyte'])
        ->and($kept)->not->toHaveKeys(['logo_img', 'confirmed_distinct', 'base_version', 'verified_version']);

    Livewire::test(CreateBsfVerified::class)
        ->assertSet('data.full_name', 'Kananga Blood Bank')
        ->assertSet('data.latitude', 11.0042)
        // what the draft did not hold starts as it would have: the seven work days, full
        ->assertSet('data.work_days_and_hrs', fn (mixed $days): bool => count((array) $days) === 7)
        ->assertNotified('Your unfinished entry was restored');
});

it('does not restore an unverified facility that has been verified since (R8.4, R3.2)', function (): void {
    spAdmin($this);
    T::seedReferenceData();

    $staff = T::staff(T::user(T::profile('Ana', 'Staff')), T::facility('Ormoc Blood Bank'), 'STAFF');
    $placeholder = app(CreateUnverifiedFacilityAction::class)->handle('Kananga Health Center', $staff);

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form(['promote_from_bsf_id' => $placeholder->bsf_id]))
        ->call('keepDraft');

    expect(spDraft('admin', 'create-verified-facility'))->toHaveKey('promote_from_bsf_id');

    app(CreateVerifiedFacilityAction::class)->handle(F::form(['full_name' => 'Kananga Health Center', 'display_name' => 'Kananga Health Center', 'logo_img' => 'bsf/logos/kananga.png']), Auth::user(), $placeholder);

    Livewire::test(CreateBsfVerified::class)
        ->assertSet('data.promote_from_bsf_id', null)
        ->assertSet('data.complete_address', 'San Pablo Street, Ormoc City, Leyte');
});

it('deletes the facility draft once the facility is created, and on Discard draft (R8.4)', function (): void {
    spAdmin($this);

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form())
        ->call('keepDraft')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(BsfVerified::query()->where('display_name', 'Ormoc City Blood Bank')->exists())->toBeTrue()
        ->and(FormDraft::query()->count())->toBe(0);

    Livewire::test(CreateBsfVerified::class)
        ->fillForm(F::form(['full_name' => 'Second Bank', 'display_name' => 'Second']))
        ->call('keepDraft')
        ->callAction('discardDraft')
        ->assertRedirect(CreateBsfVerified::getUrl());

    expect(FormDraft::query()->count())->toBe(0);
});

it('keeps the drive being hosted and fills the form with it when it opens again (R8.4)', function (): void {
    $bank = spFacility($this);

    Livewire::test(CreateBloodDrive::class)
        ->fillForm(spDrive())
        ->call('keepDraft');

    expect(spDraft('bsf:'.$bank->getKey(), 'create-blood-drive'))->toMatchArray(['venue_name' => 'Ormoc City Hall', 'organization_partners' => ['Red Cross']]);

    Livewire::test(CreateBloodDrive::class)
        ->assertSet('data.venue_name', 'Ormoc City Hall')
        ->assertSet('data.start', '2026-10-20 08:00:00')
        ->assertNotified('Your unfinished entry was restored');
});

it('leaves out of a restored drive a start that has passed, with the end that went with it (R8.4, R5.3)', function (): void {
    $bank = spFacility($this);

    Livewire::test(CreateBloodDrive::class)
        ->fillForm(spDrive(['start' => '2026-10-04 08:00', 'end' => '2026-10-04 18:00']))
        ->call('keepDraft');

    $this->travel(3)->days();

    Livewire::test(CreateBloodDrive::class)
        ->assertSet('data.start', null)
        ->assertSet('data.end', null)
        ->assertSet('data.venue_name', 'Ormoc City Hall');
});

it('deletes the drive draft once the drive is created (R8.4)', function (): void {
    spFacility($this);

    Livewire::test(CreateBloodDrive::class)
        ->fillForm(spDrive())
        ->call('keepDraft')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(BloodDrive::query()->count())->toBe(1)
        ->and(FormDraft::query()->count())->toBe(0);
});
