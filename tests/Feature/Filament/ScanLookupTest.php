<?php

use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Filament\Pages\Auth\AccountSettings;
use App\Models\Donor;
use App\Models\DonorAccount;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R8.1 — the donor's own code.
|
| The donor QR is asserted through the page that renders it, since R8.1-TAC
| names `donor_accounts.id` as the encoded value and the account settings page as
| its home. Scanning is tested in UniversalScanTest.
*/

beforeEach(function (): void {
    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, BsfStaffRole::Administrator->value);

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

/**
 * A donor who has registered for an account, which is what gives them the code
 * R8.1 scans.
 */
function scanDonor(?Donor $donor = null): Donor
{
    $donor ??= T::donor(T::profile('Code', 'Bearer'));

    // Past the first-login gates, so the account settings page is the settings
    // page rather than a gate.
    $user = T::user($donor->profile);
    $user->update([
        'require_pw_change' => false,
        'termsconditions_consented' => true,
    ]);

    DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'active_status' => 'ACTIVE',
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $donor->fresh();
}

function scanDonorCode(Donor $donor): string
{
    return (string) $donor->user->donorAccount->id;
}

it('renders the donor code as a QR on the account settings page', function (): void {
    $donor = scanDonor();
    $code = scanDonorCode($donor);

    $this->actingAs($donor->user, 'facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));

    // The QR itself is an opaque SVG, so what is asserted is that one was
    // rendered and that the raw code is on the page beside it, for a screen that
    // will not scan.
    $html = Livewire::test(AccountSettings::class)->html();

    expect($html)->toContain('<svg')->toContain($code);
});

it('hides the donor code while the forced password change is outstanding', function (): void {
    // R1.8's gate: the code is not something to hand over on the password
    // screen, and this page is where that gate lives.
    $donor = scanDonor();
    $user = $donor->user;
    $user->update(['require_pw_change' => true]);

    $this->actingAs($user->fresh(), 'facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));

    expect(Livewire::test(AccountSettings::class)->html())
        ->not->toContain(scanDonorCode($donor));
});

it('shows no donor code section to a user without a donor account', function (): void {
    $user = T::user(T::profile('Staff', 'Only'));

    $this->actingAs($user, 'facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));

    expect(Livewire::test(AccountSettings::class)->html())
        ->not->toContain('Your donor code');
});

it('gates the donor profile page to blood-bank staff', function (): void {
    expect($this->staffUser->can('view', T::donor(T::profile('Any', 'Body'))))->toBeTrue();

    $station = T::facility('Ridge Outlet', BsfKind::BloodStation);
    $stationStaff = T::staff(T::user(T::profile('Sta', 'Tion')), $station, BsfStaffRole::Staff->value);
    Filament::setTenant($station);

    expect($stationStaff->user->can('view', T::donor(T::profile('Any', 'Body'))))->toBeFalse();
});

it('routes the donor view page to the scan destination', function (): void {
    expect(DonorResource::getPages())->toHaveKey('view');

    expect(DonorResource::getUrl('view', ['record' => T::donor(T::profile('Url', 'Check'))]))
        ->toContain('donors/');
});
