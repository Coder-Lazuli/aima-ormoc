<?php

use App\Enums\DonorAccountStatus;
use App\Filament\Donor\Pages\AccountContacts;
use App\Models\Audit;
use App\Models\ConsentedDonorLiveBarangayLoc;
use App\Models\ConsentedLivetrackingDonorAcc;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
});

it('keeps consent off when the donor cancels the opt-in confirmation', function (): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');

    Livewire\Livewire::test(AccountContacts::class)
        ->assertSee('Location sharing')
        ->assertSee('role="switch"', false)
        ->assertSee('aria-checked="false"', false)
        ->set('locationSharing', true)
        ->assertActionMounted('grantConsent')
        ->assertSet('locationSharing', false)
        ->unmountAction()
        ->assertSet('locationSharing', false)
        ->assertNotDispatched('donor-location-requested');

    expect(ConsentedLivetrackingDonorAcc::query()->count())->toBe(0);
});

it('grants consent and requests a location without claiming a report was received', function (): void {
    $this->travelTo('2026-10-22 12:00:00');
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');

    $page = Livewire\Livewire::test(AccountContacts::class)
        ->assertActionExists(
            TestAction::make('privacyNotice')->schemaComponent('location-consent', schema: 'content'),
            fn (Action $action): bool => $action->isIconButton()
                && $action->getTooltip() === 'Privacy notice'
                && $action->getUrl() === route('terms').'#part-b--data-privacy-notice',
        )
        ->set('locationSharing', true)
        ->assertActionMounted('grantConsent')
        ->callMountedAction()
        ->assertSet('locationSharing', true)
        ->assertSee('aria-checked="true"', false)
        // A plain toggle (owner, 2026-11-07): nothing about the place, the times or updating by hand.
        ->assertDontSee('No location shared yet')
        ->assertDontSee('Update location')
        ->assertDontSee('Shared location (barangay)')
        ->assertDontSee('Location last updated')
        ->assertDontSee('Consent given')
        ->assertDontSee('Turn on location sharing');
    $consent = $user->donorAccount->liveTrackingConsent()->firstOrFail();

    $page->assertDispatched('donor-location-requested', consentId: $consent->id);
    expect($consent->consented_at->format('Y-m-d H:i:s'))->toBe('2026-10-22 12:00:00');
    expect($user->donorAccount->liveTrackingConsent()->count())->toBe(1);
    expect(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(0);
});

it('keeps sharing on when withdrawal is cancelled and turns it off after confirmation', function (): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $consent = ConsentedLivetrackingDonorAcc::query()->create([
        'donor_acc_id' => $user->donorAccount->id,
        'consented_at' => now(),
    ]);

    $page = Livewire\Livewire::test(AccountContacts::class)
        ->assertSet('locationSharing', true)
        ->set('locationSharing', false)
        ->assertActionMounted('withdraw-live-tracking-consent')
        ->assertSet('locationSharing', true)
        ->unmountAction()
        ->assertSet('locationSharing', true)
        ->assertNotDispatched('donor-location-withdrawn');

    $this->assertModelExists($consent);

    $page->set('locationSharing', false)
        ->callMountedAction()
        ->assertSet('locationSharing', false)
        ->assertDispatched('donor-location-withdrawn');

    $this->assertModelMissing($consent);
});

it('stores only a snapped barangay and keeps the one report for the hour', function (): void {
    $this->travelTo('2026-10-22 12:00:00');
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(AccountContacts::class)->callAction('grantConsent');
    $consent = $user->donorAccount->liveTrackingConsent()->firstOrFail();
    $auditCount = Audit::query()->count();

    $page->call('reportLocation', $consent->id, ['latitude' => 11.004237, 'longitude' => 124.61129])
        ->assertHasNoErrors()
        ->assertNotified('Location sharing is on');
    $location = $consent->liveBarangayLocs()->firstOrFail();

    expect($location->liveBarangay->name)->toBe('Barangay South');
    expect(json_encode([$page->snapshot, $page->effects]))->not->toContain('11.004237', '124.61129');
    expect(Audit::query()->count())->toBe($auditCount);

    // Within the hour a second report is accepted and changes nothing (R2.8).
    $this->travelTo('2026-10-22 12:05:00');
    $page->call('reportLocation', $consent->id, ['latitude' => 11.02262, 'longitude' => 124.60315])->assertHasNoErrors();

    expect($location->fresh()->updated_at->format('Y-m-d H:i:s'))->toBe('2026-10-22 12:00:00');
    expect($location->fresh()->liveBarangay->name)->toBe('Barangay South');

    $this->travelTo('2026-10-22 13:01:00');
    $page->call('reportLocation', $consent->id, ['latitude' => 11.02262, 'longitude' => 124.60315])->assertHasNoErrors();

    expect($consent->liveBarangayLocs()->count())->toBe(1);
    expect($location->fresh()->liveBarangay->name)->toBe('Cogon Combado');
});

it('tells the donor what they agree to when turning sharing on, without saying updates happen only on request', function (): void {
    $this->actingAs(RequestFixtures::donor('O'), 'donor');

    $page = Livewire\Livewire::test(AccountContacts::class)->mountAction('grantConsent');
    $description = (string) $page->instance()->getMountedAction()->getModalDescription();

    expect($description)->toContain('Your browser will ask for location access')
        ->and($description)->toContain('Only the nearest barangay is saved, never your exact position')
        ->and($description)->toContain('On the Aima app it is refreshed automatically, about once an hour')
        ->and($description)->toContain('permanently deletes it')
        ->and($description)->not->toContain('only when you request them');
});
it('stores a new location when the donor turns sharing off and on again within the hour (R2.4, B144)', function (): void {
    Sleep::fake();
    $this->travelTo('2026-11-16 12:00:00');
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(AccountContacts::class)->callAction('grantConsent');
    $first = $user->donorAccount->liveTrackingConsent()->firstOrFail();
    $page->call('reportLocation', $first->id, ['latitude' => 11.004237, 'longitude' => 124.61129])->assertHasNoErrors();

    $page->set('locationSharing', false)->callMountedAction()->assertDispatched('donor-location-withdrawn');
    $this->travelTo('2026-11-16 12:10:00');
    $page->set('locationSharing', true)->callMountedAction();
    $second = $user->donorAccount->liveTrackingConsent()->firstOrFail();
    $page->call('reportLocation', $second->id, ['latitude' => 11.02262, 'longitude' => 124.60315])->assertHasNoErrors();

    expect($second->liveBarangayLocs()->firstOrFail()->liveBarangay->name)->toBe('Cogon Combado');
});

it('waits out the rest of two seconds before a toggle that follows another, and never for the first (R2.4, B144)', function (): void {
    Sleep::fake();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00.000'));
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(AccountContacts::class)->callAction('grantConsent');

    Sleep::assertNeverSlept();

    // Half a second later the donor turns it off: the action waits the other second and a half, then does it.
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00.500'));
    $page->set('locationSharing', false)->callMountedAction()->assertDispatched('donor-location-withdrawn');

    Sleep::assertSlept(fn ($duration): bool => (int) $duration->totalMilliseconds === 1500, 1);
    expect(ConsentedLivetrackingDonorAcc::query()->count())->toBe(0);
});

it('does not hold a toggle back once two seconds have passed (R2.4, B144)', function (): void {
    Sleep::fake();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00.000'));
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(AccountContacts::class)->callAction('grantConsent');

    $this->travelTo(Carbon::parse('2026-11-16 12:00:02.100'));
    $page->set('locationSharing', false)->callMountedAction()->assertDispatched('donor-location-withdrawn');

    Sleep::assertNeverSlept();
});

it('keeps the toggle wait to each donor (R2.4, B144)', function (): void {
    Sleep::fake();
    $this->travelTo(Carbon::parse('2026-11-16 12:00:00.000'));
    $first = RequestFixtures::donor('O');
    $this->actingAs($first, 'donor');
    Livewire\Livewire::test(AccountContacts::class)->callAction('grantConsent');

    $other = RequestFixtures::donor('A');
    $this->actingAs($other, 'donor');
    Livewire\Livewire::test(AccountContacts::class)->callAction('grantConsent');

    Sleep::assertNeverSlept();
});

it('refuses reports without the donors current consent including delayed and foreign reports', function (string $scenario): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $consentId = 999999;

    if ($scenario === 'other donor') {
        $other = RequestFixtures::donor('O');
        $consentId = ConsentedLivetrackingDonorAcc::query()->create([
            'donor_acc_id' => $other->donorAccount->id,
            'consented_at' => now(),
        ])->id;
    }

    if ($scenario === 'withdrawn and re-enabled') {
        $old = ConsentedLivetrackingDonorAcc::query()->create([
            'donor_acc_id' => $user->donorAccount->id,
            'consented_at' => now(),
        ]);
        $consentId = $old->id;
        $old->delete();
        ConsentedLivetrackingDonorAcc::query()->create([
            'donor_acc_id' => $user->donorAccount->id,
            'consented_at' => now(),
        ]);
    }

    Livewire\Livewire::test(AccountContacts::class)
        ->call('reportLocation', $consentId, ['latitude' => 11.004237, 'longitude' => 124.61129]);

    expect(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(0);
})->with(['no consent', 'other donor', 'withdrawn and re-enabled']);

it('rejects invalid positions without changing the last report', function (array $position, string $error): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(AccountContacts::class)->callAction('grantConsent');
    $consent = $user->donorAccount->liveTrackingConsent()->firstOrFail();
    $page->call('reportLocation', $consent->id, ['latitude' => 11.004237, 'longitude' => 124.61129]);
    $barangayId = $consent->liveBarangayLocs()->firstOrFail()->live_barangay_id;

    $page->call('reportLocation', $consent->id, $position)->assertHasErrors($error);

    expect($consent->liveBarangayLocs()->firstOrFail()->live_barangay_id)->toBe($barangayId);

    $page->call('reportLocation', $consent->id, ['latitude' => 11.004237, 'longitude' => 124.61129])
        ->assertHasNoErrors();
})->with([
    'missing latitude' => [['longitude' => 124.61129], 'position.latitude'],
    'not numeric' => [['latitude' => 'not a location', 'longitude' => 124.61129], 'position.latitude'],
    'outside supported area' => [['latitude' => 52, 'longitude' => 4], 'position.latitude'],
    'unexpected account' => [['latitude' => 11.004237, 'longitude' => 124.61129, 'donor_acc_id' => 'other'], 'position'],
]);

it('refuses location updates after donor access becomes inactive', function (DonorAccountStatus $status): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(AccountContacts::class)->callAction('grantConsent');
    $consent = $user->donorAccount->liveTrackingConsent()->firstOrFail();
    $user->donorAccount->update(['active_status' => $status]);

    $page->call('reportLocation', $consent->id, ['latitude' => 11.004237, 'longitude' => 124.61129])
        ->assertForbidden();

    expect(ConsentedDonorLiveBarangayLoc::query()->count())->toBe(0);
})->with([DonorAccountStatus::Deactivated, DonorAccountStatus::Suspended]);

it('refuses opt-in if donor access becomes inactive during confirmation', function (DonorAccountStatus $status): void {
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(AccountContacts::class)->mountAction('grantConsent');
    $user->donorAccount->update(['active_status' => $status]);

    $page->callMountedAction()->assertForbidden();

    expect(ConsentedLivetrackingDonorAcc::query()->count())->toBe(0);
})->with([DonorAccountStatus::Deactivated, DonorAccountStatus::Suspended]);

it('handles device permission errors and discarded callbacks in the browser', function (): void {
    $node = (new ExecutableFinder)->find('node');

    if ($node === null) {
        $this->markTestSkipped('node is not available on this machine.');
    }

    $process = new Process([$node, base_path('tests/js/donor-location-consent.test.mjs')], base_path());
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
});
