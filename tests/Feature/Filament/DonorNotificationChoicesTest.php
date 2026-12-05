<?php

use App\Enums\DonorNotificationGroup;
use App\Filament\Donor\Pages\AccountNotifications;
use App\Models\DonorOperationalNotifBreak;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

/*
| R6.4: a donor switches off groups of operational notices, one setting for all their contacts, and can take a break
| that pauses everything. Only the switched-off groups are stored. The senders' side is in R62, R63 and R53's tests.
*/

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $this->user = RequestFixtures::donor('O');
    $this->account = $this->user->donorAccount;
    $this->actingAs($this->user, 'donor');
});

it('stores only the groups the donor switched off, and brings one back by switching it on (R6.4)', function (): void {
    Livewire::test(AccountNotifications::class)
        ->set('data.groups.BLOOD_REQUESTS', false)
        ->set('data.groups.DRIVE_CHANGES', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->account->notificationOptOuts()->get()->map(fn ($optOut) => $optOut->group)->all())
        ->toEqualCanonicalizing([DonorNotificationGroup::BloodRequests, DonorNotificationGroup::DriveChanges]);

    Livewire::test(AccountNotifications::class)
        ->assertSet('data.groups.BLOOD_REQUESTS', false)
        ->assertSet('data.groups.ELIGIBILITY', true)
        ->set('data.groups.BLOOD_REQUESTS', true)
        ->call('save');

    expect($this->account->notificationOptOuts()->count())->toBe(1);
});

it('starts and ends a break, keeping the donor\'s choices through it (R6.4)', function (): void {
    $this->account->notificationOptOuts()->create(['group' => DonorNotificationGroup::DriveAnnouncements]);

    $page = Livewire::test(AccountNotifications::class)
        ->callAction('startBreak', ['amount' => 2, 'unit' => 'weeks'])
        ->assertHasNoActionErrors();

    $break = DonorOperationalNotifBreak::query()->where('donor_acc_id', $this->account->getKey())->sole();

    expect($break->isRunning())->toBeTrue()
        ->and($break->break_until->isSameDay(now()->addDays(14)))->toBeTrue();

    // While the break runs the choices cannot be changed, and they are still there.
    $page->set('data.groups.ELIGIBILITY', false)->call('save');

    expect($this->account->notificationOptOuts()->count())->toBe(1);

    $page->callAction('endBreak')->assertHasNoActionErrors();

    expect(DonorOperationalNotifBreak::query()->count())->toBe(0)
        ->and($this->account->notificationOptOuts()->count())->toBe(1);
});

it('suggests six months, in two fields: a number and a unit the donor can change (R6.4)', function (): void {
    Livewire::test(AccountNotifications::class)
        ->mountAction('startBreak')
        ->assertActionDataSet(['amount' => 6, 'unit' => 'months']);
});

it('starts the break the donor typed, with the suggestion as it stands (R6.4)', function (): void {
    Livewire::test(AccountNotifications::class)
        ->callAction('startBreak', ['amount' => 6, 'unit' => 'months'])
        ->assertHasNoActionErrors();

    $break = DonorOperationalNotifBreak::query()->where('donor_acc_id', $this->account->getKey())->sole();

    expect($break->break_until->isSameDay(now()->addMonthsNoOverflow(6)))->toBeTrue();
});

it('refuses a break longer than a year, says so, and starts nothing (R6.4)', function (): void {
    Livewire::test(AccountNotifications::class)
        ->callAction('startBreak', ['amount' => 13, 'unit' => 'months'])
        ->assertNotified('The break was not started');

    expect(DonorOperationalNotifBreak::query()->count())->toBe(0);
});

it('needs a number of one or more in the number field (R6.4)', function (): void {
    Livewire::test(AccountNotifications::class)
        ->callAction('startBreak', ['amount' => 0, 'unit' => 'days'])
        ->assertHasActionErrors(['amount']);

    expect(DonorOperationalNotifBreak::query()->count())->toBe(0);
});
