<?php

use App\Actions\StartDonationAttemptAction;
use App\Enums\BsfStaffRole;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ListDonationAttempts;
use App\Filament\Facility\Resources\DonationAttempts\Pages\RecordDonationAttempt;
use App\Filament\Facility\Resources\Donors\Pages\ViewDonor;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Models\DonorAccount;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\DonationAttemptTestSupport as T;

/*
 * R4.1 — an attempt is started on the donor's own page, where the action is
 * enabled only for a donor who is eligible, and the page says why when not.
 */

beforeEach(function (): void {
    $this->staffUser = T::user(T::profile('System'));
    $this->tenant = T::facility('Ormoc Blood Bank');
    T::staff($this->staffUser, $this->tenant, BsfStaffRole::Administrator->value);

    Auth::guard('facility')->login($this->staffUser);
    Auth::shouldUse('facility');
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Filament::setTenant($this->tenant);
});

function pageStaff(): BsfStaffAccount
{
    return Filament::auth()->user()->bsfStaffAccount;
}

function donatedDaysAgo(object $test, Donor $donor, int $days): DonationAttempt
{
    return DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $test->tenant->getKey(),
        'status' => DonationAttemptStatus::Donated->value,
        'ended_at' => now()->subDays($days),
    ]);
}

it('enables Start donation attempt only for a donor who may start one, and opens the wizard with that donor (R4.1, R2.1)', function (): void {
    $eligible = T::donor(T::profile('Eligible'));

    $suspendedProfile = T::profile('Suspended');
    $suspended = T::donor($suspendedProfile);
    DonorAccount::factory()->create(['user_id' => T::user($suspendedProfile)->id, 'active_status' => 'SUSPENDED']);

    $busy = T::donor(T::profile('Busy'));
    app(StartDonationAttemptAction::class)->handle(donor: $busy, bloodBank: $this->tenant, actor: pageStaff());

    $deferred = T::donor(T::profile('Deferred'));
    $deferred->forceFill(['deferral_status' => DeferralSeverity::Temporary->value, 'deferred_until' => now()->addDays(20)->toDateString()])->save();

    $recent = T::donor(T::profile('Recent'));
    donatedDaysAgo($this, $recent, 30);

    foreach ([$eligible, $suspended] as $donor) {
        Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])
            ->assertActionEnabled('startAttempt')
            ->assertActionHasUrl('startAttempt', RecordDonationAttempt::getUrl(['donor' => $donor->getKey()]));
    }

    foreach ([$busy, $deferred, $recent] as $donor) {
        Livewire::test(ViewDonor::class, ['record' => $donor->getKey()])->assertActionDisabled('startAttempt');
    }
});

it('opens the wizard with the donor already picked, and never carries over one who could not be (R4.1, R6.3)', function (): void {
    $eligible = T::donor(T::profile('Eligible'));
    $deferred = T::donor(T::profile('Deferred'));
    $deferred->forceFill(['deferral_status' => DeferralSeverity::Indefinite->value])->save();
    $recent = T::donor(T::profile('Recent'));
    donatedDaysAgo($this, $recent, 30);

    Livewire::withQueryParams(['donor' => $eligible->getKey()])->test(RecordDonationAttempt::class)
        ->assertSet('data.profile_id', $eligible->profile_id);

    foreach ([$deferred, $recent] as $donor) {
        Livewire::withQueryParams(['donor' => $donor->getKey()])->test(RecordDonationAttempt::class)
            ->assertSet('data.profile_id', null);
    }

    Livewire::test(RecordDonationAttempt::class)->assertSet('data.profile_id', null);
});
it('makes the action itself refuse a donor inside the interval, whatever the page shows (R4.1, R6.3)', function (): void {
    $donor = T::donor(T::profile('Bypass'));
    donatedDaysAgo($this, $donor, 10);

    expect(fn () => app(StartDonationAttemptAction::class)->handle(donor: $donor, bloodBank: $this->tenant, actor: pageStaff()))
        ->toThrow(ValidationException::class, 'can donate again on');

    expect(DonationAttempt::query()->where('donor_id', $donor->id)->where('status', DonationAttemptStatus::WaitingInterview->value)->count())->toBe(0);
});

it('holds the page, the list and the action to one definition of eligible (R4.1)', function (): void {
    $cases = [];

    $cases['plain'] = T::donor(T::profile('Plain'));

    $cases['permanent'] = T::donor(T::profile('Permanent'));
    $cases['permanent']->forceFill(['deferral_status' => DeferralSeverity::Permanent->value])->save();

    $cases['temporary running'] = T::donor(T::profile('TempRunning'));
    $cases['temporary running']->forceFill(['deferral_status' => DeferralSeverity::Temporary->value, 'deferred_until' => now()->addDays(5)->toDateString()])->save();

    $cases['temporary lapsed'] = T::donor(T::profile('TempLapsed'));
    $cases['temporary lapsed']->forceFill(['deferral_status' => DeferralSeverity::Temporary->value, 'deferred_until' => now()->subDays(5)->toDateString()])->save();

    $cases['recent'] = T::donor(T::profile('Recent'));
    donatedDaysAgo($this, $cases['recent'], 40);

    $cases['past interval'] = T::donor(T::profile('PastInterval'));
    donatedDaysAgo($this, $cases['past interval'], 100);

    $cases['open attempt'] = T::donor(T::profile('Open'));
    app(StartDonationAttemptAction::class)->handle(donor: $cases['open attempt'], bloodBank: $this->tenant, actor: pageStaff());

    foreach ($cases as $name => $donor) {
        $fresh = $donor->fresh();

        $inList = Donor::query()->eligibleForAttempt()->whereKey($fresh->getKey())->exists();

        expect($fresh->eligibility()['eligible'])->toBe($inList, "page vs list for {$name}")
            ->and($fresh->isEligibleForAttempt())->toBe($inList, "method vs list for {$name}");
    }
});

it('makes Record donation attempt a link to the wizard (R4.1)', function (): void {
    Livewire::test(ListDonationAttempts::class)
        ->assertActionHasUrl('recordDonation', RecordDonationAttempt::getUrl());
});

it('disables Start donation attempt for a donor past 65 and the action refuses it too (R4.1)', function (): void {
    $elder = T::donor(T::profile('Elder'));
    $elder->profile->update(['birthdate' => now()->subYearsNoOverflow(66)->toDateString()]);
    $sixtyFive = T::donor(T::profile('Sixtyfive'));
    $sixtyFive->profile->update(['birthdate' => now()->subYearsNoOverflow(66)->addDay()->toDateString()]);

    Livewire::test(ViewDonor::class, ['record' => $elder->getKey()])
        ->assertActionDisabled('startAttempt');

    Livewire::test(ViewDonor::class, ['record' => $sixtyFive->getKey()])->assertActionEnabled('startAttempt');

    expect(fn () => app(StartDonationAttemptAction::class)->handle(donor: $elder->fresh(), bloodBank: $this->tenant, actor: pageStaff()))
        ->toThrow(ValidationException::class, 'over the age limit');
});
