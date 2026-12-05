<?php

use App\Enums\BsfStaffRole;
use App\Filament\Facility\Resources\Donors\Pages\ListDonors;
use App\Models\Donor;
use App\Models\DonorAccount;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as T;

/*
 * R4.1, R8.1 — the donor directory is for finding people (scanning is the header's, UniversalScanTest).
 */

beforeEach(function (): void {
    (new AuditActionTypeSeeder)->run();

    $this->staffUser = T::user(T::profile('System'));
    $this->tenant = T::facility('Ormoc Blood Bank');
    T::staff($this->staffUser, $this->tenant, BsfStaffRole::Administrator->value);

    Auth::guard('facility')->login($this->staffUser);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($this->tenant);
});

function scanDonorWithAccount(string $lastName): array
{
    $profile = T::profile($lastName);
    $donor = T::donor($profile);
    $account = DonorAccount::factory()->create(['user_id' => T::user($profile)->id]);

    return [$donor, $account];
}

it('has no add button in the donor directory (R4.4)', function (): void {
    Livewire::test(ListDonors::class)->assertActionDoesNotExist('create');
});

it('finds a donor by account code in one place, for both scans (R8.1)', function (): void {
    [$donor, $account] = scanDonorWithAccount('Shared');

    expect(Donor::findByAccountCode((string) $account->id)?->getKey())->toBe($donor->getKey())
        ->and(Donor::findByAccountCode('  '.$account->id.'  ')?->getKey())->toBe($donor->getKey())
        ->and(Donor::findByAccountCode('not-a-code'))->toBeNull();
});
