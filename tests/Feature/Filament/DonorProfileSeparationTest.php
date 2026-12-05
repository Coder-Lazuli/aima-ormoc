<?php

use App\Actions\MarkDriveWillingAction;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\DonorAccountStatus;
use App\Filament\Donor\Pages\AccountContacts;
use App\Filament\Donor\Pages\BloodDrives;
use App\Filament\Donor\Pages\DonorProfile\DonorAccess;
use App\Filament\Donor\Pages\DonorProfile\Eligibility;
use App\Filament\Donor\Pages\DonorProfile\History;
use App\Filament\Donor\Pages\DonorProfile\LocationConsent;
use App\Filament\Donor\Pages\DonorProfile\Overview;
use App\Models\Audit;
use App\Models\BarangayRegistered;
use App\Models\BloodDrive;
use App\Models\BsfVerified;
use App\Models\ConsentedDonorLiveBarangayLoc;
use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\DonationAttempt;
use App\Models\DonationAttemptTimeline;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\User;
use App\Models\UserTrustedDevice;
use Database\Factories\RegisteredLocation;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

function sepDonorWith(array $attributes = [], string $activeStatus = 'ACTIVE'): User
{
    $user = User::factory()->create([
        'password' => bcrypt('password'),
        'status' => 'UNVERIFIED',
        'verified_at' => now(),
        'require_pw_change' => false,
        'termsconditions_consented' => true,
        ...$attributes,
    ]);

    DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $user->id,
        'active_status' => $activeStatus,
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $user->fresh();
}

function sepTrustDevice(User $user): string
{
    $deviceId = 'sep-test-device-'.$user->id;

    UserTrustedDevice::query()->create([
        'user_id' => $user->id,
        'device_id' => $deviceId,
        'platform' => 'WEB',
        'trusted_at' => now(),
    ]);

    return $deviceId;
}

function sepReadyDonor(?string $bloodType = 'O', ?string $rhFactor = 'POSITIVE'): User
{
    $user = RequestFixtures::donor($bloodType, $rhFactor);
    DonationAttempt::factory()->create([
        'donor_id' => $user->donor->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => now()->subDays(100),
        'ended_at' => now()->subDays(100),
    ]);

    return $user;
}

it('keeps donation information off the account security page', function (): void {
    $user = sepDonorWith();
    Donor::factory()->create([
        'profile_id' => $user->profile_id,
        'deferral_status' => 'INDEFINITE',
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get('/donor/profile')
        ->assertOk()
        ->assertDontSee('Your donor code')
        ->assertDontSee('Currently deferred')
        ->assertDontSee('Live location tracking');
});

it('shows donor code, summary and top sub-navigation on the overview', function (): void {
    $user = sepDonorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => now()->subDays(100),
        'ended_at' => now()->subDays(100),
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'details' => ['reason' => 'private clinical sentinel'],
        'recorded_by' => $attempt->created_by,
        'occured_at' => now()->subDays(100),
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get(Overview::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('Your donor code')
        ->assertSee($user->donorAccount->id)
        ->assertSee('Overview')
        ->assertSee('Eligibility')
        ->assertDontSee('Location consent')
        ->assertDontSee('Donor access')
        ->assertSee('History')
        ->assertSee('Total donations')
        ->assertDontSee('Donation history');
});

it('gives the security page the same content width as the other account settings pages', function (): void {
    $user = sepDonorWith();
    $deviceId = sepTrustDevice($user);

    $contentWidth = function (string $path) use ($user, $deviceId): string {
        $response = $this->actingAs($user, 'donor')
            ->withCookie('device_id', $deviceId)
            ->get($path)
            ->assertOk();

        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());

        $main = (new DOMXPath($document))->query('//main[@id="fi-main-content"]')->item(0);
        $widthClasses = preg_grep('/^fi-width-/', explode(' ', $main->getAttribute('class')));

        expect($widthClasses)->not->toBeEmpty();

        return (string) reset($widthClasses);
    };

    expect($contentWidth('/donor/profile'))->toBe($contentWidth('/donor/account-contacts'));
});

it('sends the donor user menu name entry to account contacts', function (): void {
    $user = sepDonorWith();
    $name = trim($user->profile->first_name.' '.$user->profile->last_name);

    $response = $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get('/donor/home')
        ->assertOk();

    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());

    $profileLink = null;

    foreach ((new DOMXPath($document))->query('//a[contains(@class, "fi-dropdown-list-item")]') as $anchor) {
        if (trim($anchor->textContent) === $name) {
            $profileLink = $anchor;

            break;
        }
    }

    expect($profileLink)->not->toBeNull();
    expect($profileLink->getAttribute('href'))->toBe(AccountContacts::getUrl(panel: 'donor'));
});

it('shows only the signed-in donor visits on the dedicated history page', function (): void {
    $user = sepDonorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'status' => DonationAttemptStatus::Donated,
        'started_at' => now()->subDays(100),
        'ended_at' => now()->subDays(100),
    ]);
    DonationAttemptTimeline::query()->create([
        'donation_attempt_id' => $attempt->id,
        'action' => DonationAction::Donated,
        'details' => ['reason' => 'private clinical sentinel'],
        'recorded_by' => $attempt->created_by,
        'occured_at' => now()->subDays(100),
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get(History::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('Donation history')
        ->assertSee('Donated')
        ->assertSee('Overview')
        ->assertDontSee('private clinical sentinel')
        ->assertDontSee('Your donor code');
});

it('shows eligibility on its own page without the donor code', function (): void {
    $user = sepDonorWith();
    Donor::factory()->create([
        'profile_id' => $user->profile_id,
        'deferral_status' => 'INDEFINITE',
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('Currently deferred')
        ->assertSee('Donation eligibility')
        ->assertSee('Overview')
        ->assertDontSee('Your donor code')
        ->assertDontSee('Live location consent');
});

it('explains return status and shows only relevant deferral dates', function (?string $donatedOn, ?string $deferral, ?string $until, string $status, ?string $dateLabel, string $color, Heroicon $icon): void {
    $this->travelTo('2026-10-22 12:00:00');
    $user = sepDonorWith();
    $donor = Donor::factory()->create([
        'profile_id' => $user->profile_id,
        'deferral_status' => $deferral,
        'deferred_until' => $until,
    ]);

    if ($donatedOn !== null) {
        DonationAttempt::factory()->create([
            'donor_id' => $donor->id,
            'status' => DonationAttemptStatus::Donated,
            'started_at' => $donatedOn,
            'ended_at' => $donatedOn,
        ]);
    }

    $response = $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee($status)
        ->assertSee('Staff will check that you can donate when you arrive.')
        ->assertDontSee('No expiry date')
        ->assertDontSee('Rest, eat a meal, drink water');

    if ($dateLabel !== null) {
        $response->assertSee($dateLabel)->assertSee('Oct 30, 2026');
    }

    if ($color === 'success') {
        $response->assertDontSee('Donation locations')
            ->assertDontSee('You can help');
    } else {
        $response->assertSee(route('facilities.index'))
            ->assertDontSee('You can help');
    }

    Livewire\Livewire::test(Eligibility::class)
        ->assertSchemaComponentExists('donation-eligibility.donation_eligibility', schema: 'content', checkComponentUsing: fn (TextEntry $entry): bool => $entry->isBadge()
            && $entry->getColor($entry->getState()) === $color
            && $entry->getIcon($entry->getState()) === $icon);
})->with([
    'no completed donation' => [null, null, null, 'No completed donation recorded', null, 'info', Heroicon::OutlinedInformationCircle],
    'ready to return' => ['2026-07-01', null, null, 'Ready for screening', null, 'success', Heroicon::OutlinedCheckCircle],
    'expired temporary deferral' => ['2026-07-01', 'TEMPORARY', '2026-10-20', 'Ready for screening', null, 'success', Heroicon::OutlinedCheckCircle],
    'waiting for interval' => ['2026-10-01', null, null, 'Return for screening from Dec 30, 2026', null, 'warning', Heroicon::OutlinedClock],
    'interval outlasts deferral' => ['2026-10-01', 'TEMPORARY', '2026-10-30', 'Return for screening from Dec 30, 2026', 'Deferral ends', 'warning', Heroicon::OutlinedClock],
    'deferral outlasts interval' => ['2026-07-01', 'TEMPORARY', '2026-10-30', 'Return for screening from Oct 30, 2026', 'Deferral ends', 'warning', Heroicon::OutlinedClock],
    'indefinite deferral' => ['2026-07-01', 'INDEFINITE', null, 'Contact a blood bank about your deferral.', null, 'danger', Heroicon::OutlinedExclamationTriangle],
    'permanent deferral' => ['2026-07-01', 'PERMANENT', null, 'Contact a blood bank if you have questions about this restriction.', null, 'danger', Heroicon::OutlinedExclamationTriangle],
]);

it('names the facility that recorded a deferral in force, so the donor knows whom to ask, and none once it is lifted (R4.3, B75)', function (): void {
    $user = sepDonorWith();
    $donor = Donor::factory()->create(['profile_id' => $user->profile_id]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => BsfVerified::factory()->create(['display_name' => 'Recording Bank'])->id,
        'status' => DonationAttemptStatus::Deferred,
        'ended_at' => now(),
    ]);
    $donor->applyDeferral(DeferralSeverity::Permanent, $attempt->getKey(), now());
    $device = sepTrustDevice($user);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', $device)
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('Deferred by')
        ->assertSee('Recording Bank');

    $donor->forceFill(['deferral_status' => null, 'deferred_until' => null])->save();

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', $device)
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertDontSee('Deferred by');
});

it('marks a temporary deferral as ended on its end date', function (): void {
    $this->travelTo('2026-10-22 00:00:00');
    $user = sepDonorWith();
    Donor::factory()->create([
        'profile_id' => $user->profile_id,
        'deferral_status' => 'TEMPORARY',
        'deferred_until' => '2026-10-22',
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertSee('Temporary deferral period ended')
        ->assertSee('Deferral ended')
        ->assertSee('Oct 22, 2026');
});

it('puts eligibility explanations and preparation in a help modal', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = sepDonorWith();
    Donor::factory()->create(['profile_id' => $user->profile_id]);
    $this->actingAs($user, 'donor');

    $page = Livewire\Livewire::test(Eligibility::class)
        ->mountAction(TestAction::make('eligibilityHelp')->schemaComponent('donation-eligibility', schema: 'content'))
        ->assertActionMounted(TestAction::make('eligibilityHelp')->schemaComponent('donation-eligibility', schema: 'content'));

    $this->blade('{{ $schema }}', ['schema' => $page->instance()->getSchema('mountedActionSchema0')])
        ->assertSee('How your return date is worked out')
        ->assertSee('The later date applies.')
        ->assertSee('Rest, eat a meal, drink water, and bring valid photo ID.');

    $page->unmountAction()
        ->assertSee('No completed donation recorded');
});

it('counts all compatible published requests still needing donations without the old suggestion cap', function (): void {
    $this->freezeTime();
    $support = RequestFixtures::support();
    $user = sepReadyDonor();
    $covered = RequestFixtures::publishedRequest($support);
    $covered->update(['requested_at' => now()->subHour()]);
    RequestFixtures::attempt($covered, DonationAttemptStatus::WaitingInterview);
    RequestFixtures::publishedRequest($support, bloodType: 'A');
    RequestFixtures::publishedRequest($support, rh: 'NEGATIVE');
    RequestFixtures::publishedRequest($support, published: false);
    $closed = RequestFixtures::publishedRequest($support);
    $closed->update(['status' => 'DONE']);
    foreach (range(0, 3) as $index) {
        $request = RequestFixtures::publishedRequest($support);
        $request->update(['requested_at' => now()->subMinutes(4 - $index), 'patient_name' => 'EligibilityPrivatePatientSentinel']);
    }

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', 'feed-device-'.$user->id)
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('You can help')
        ->assertSee('4 matching blood requests need donors.')
        ->assertSee('View requests')
        ->assertSee('/donor/open-requests')
        ->assertDontSee('View drives')
        ->assertDontSee('Find a donation location')
        ->assertDontSee('EligibilityPrivatePatientSentinel');
});

it('counts all unfinished uncancelled drives even with a page query parameter', function (): void {
    $this->freezeTime();
    $user = sepReadyDonor();
    $support = RequestFixtures::support();
    $factory = BloodDrive::factory()->hostedBy($support->facility)->state(['created_by' => $support->staff->id]);
    $factory->ongoing()->create(['venue_name' => 'Ongoing eligibility drive']);
    $factory->create(['venue_name' => 'Soon eligibility drive']);
    $factory->create(['venue_name' => 'Next eligibility drive', 'start' => now()->addWeeks(2), 'end' => now()->addWeeks(2)->addHours(4)]);
    $factory->create(['venue_name' => 'Overflow eligibility drive', 'start' => now()->addWeeks(3), 'end' => now()->addWeeks(3)->addHours(4)]);
    $factory->finished()->create(['venue_name' => 'Finished eligibility drive']);
    $factory->cancelled()->create(['venue_name' => 'Cancelled eligibility drive', 'cancelled_by' => $support->staff->id]);

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get(Eligibility::getUrl(panel: 'donor').'?page=99')
        ->assertOk()
        ->assertSee('4 blood drives are upcoming or ongoing.')
        ->assertSee('You can help')
        ->assertSee('View drives')
        ->assertSee(BloodDrives::getUrl(panel: 'donor'))
        ->assertDontSee('No matching requests need donations right now')
        ->assertDontSee('Find a donation location')
        ->assertDontSee('View requests')
        ->assertDontSee('Overflow eligibility drive')
        ->assertDontSee('Finished eligibility drive')
        ->assertDontSee('Cancelled eligibility drive');
});

it('does not suggest ways to donate while waiting deferred or already visiting', function (?string $deferral, ?string $until, int $daysSinceDonation, bool $visitOpen): void {
    $this->freezeTime();
    $user = sepReadyDonor();
    $user->donor->update(['deferral_status' => $deferral, 'deferred_until' => $until === null ? null : now()->addDays(5)]);
    DonationAttempt::query()->where('donor_id', $user->donor->id)->update([
        'started_at' => now()->subDays($daysSinceDonation),
        'ended_at' => now()->subDays($daysSinceDonation),
    ]);

    if ($visitOpen) {
        DonationAttempt::factory()->create(['donor_id' => $user->donor->id]);
    }

    RequestFixtures::publishedRequest(RequestFixtures::support());
    BloodDrive::factory()->create();

    $response = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertDontSee('You can help')
        ->assertDontSee('View requests')
        ->assertDontSee('View drives');

    if ($visitOpen) {
        $response->assertSee('You have a donation visit underway');
    }
})->with([
    'interval not passed' => [null, null, 10, false],
    'temporary deferral' => ['TEMPORARY', 'future', 100, false],
    'indefinite deferral' => ['INDEFINITE', null, 100, false],
    'permanent deferral' => ['PERMANENT', null, 100, false],
    'visit underway' => [null, null, 100, true],
]);

it('keeps a first donation visit ahead of suggestions and the donation-location button', function (): void {
    $user = RequestFixtures::donor('O');
    DonationAttempt::factory()->create(['donor_id' => $user->donor->id]);

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('You have a donation visit underway')
        ->assertDontSee('Donation locations')
        ->assertDontSee('You can help')
        ->assertDontSee('Find a donation location');
});

it('omits request counts without a complete blood type while keeping available drives', function (?string $bloodType, ?string $rhFactor, bool $hasDrive): void {
    $user = sepReadyDonor($bloodType, $rhFactor);
    $request = RequestFixtures::publishedRequest(RequestFixtures::support());

    if ($hasDrive) {
        BloodDrive::factory()->create();
    }

    $response = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertDontSee('Find a donation location')
        ->assertDontSee('View requests')
        ->assertDontSee('Your blood type is not fully recorded')
        ->assertDontSee('/donor/open-requests/'.$request->id);

    if ($hasDrive) {
        $response->assertSee('1 blood drive is upcoming or ongoing.')->assertSee('View drives');
    } else {
        $response->assertDontSee('You can help')->assertDontSee('View drives');
    }
})->with([
    'missing type with drives' => [null, 'POSITIVE', true],
    'missing Rh with drives' => ['O', null, true],
    'missing type without drives' => [null, 'POSITIVE', false],
    'missing Rh without drives' => ['O', null, false],
]);

it('hides the opportunity callout and location link when neither category has results', function (): void {
    $user = sepReadyDonor();

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertDontSee('Find a donation location')
        ->assertDontSee('You can help')
        ->assertDontSee('View requests')
        ->assertDontSee('View drives')
        ->assertDontSee('No matching requests need donations right now')
        ->assertDontSee('No upcoming or ongoing drives right now')
        ->assertDontSee('Donation locations');
});

it('refreshes suggestion visibility when eligibility changes while viewing a drive suggestion', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = sepReadyDonor();
    $drive = BloodDrive::factory()->create();
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(Eligibility::class)->assertSee('1 blood drive is upcoming or ongoing.');
    $user->donor->update(['deferral_status' => 'INDEFINITE']);

    $page->call('$refresh')
        ->assertDontSee('You can help')
        ->assertDontSee($drive->venue_name);

    expect($user->donorAccount->willingDonors()->where('blood_drive_id', $drive->id)->exists())->toBeFalse();
});

it('shows a drive count without participation controls including already willing donors', function (bool $alreadyWilling): void {
    $this->travelTo('2026-10-22 12:00:00');
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = sepReadyDonor();
    $drive = BloodDrive::factory()->create([
        'start' => '2026-11-01 09:00:00',
        'end' => '2026-11-01 13:00:00',
        'complete_address' => 'Detailed drive address sentinel',
    ]);
    if ($alreadyWilling) {
        app(MarkDriveWillingAction::class)->handle($drive, $user);
    }
    $this->actingAs($user, 'donor');
    Livewire\Livewire::test(Eligibility::class)
        ->assertSee('You can help')
        ->assertSee('1 blood drive is upcoming or ongoing.')
        ->assertDontSee($drive->venue_name)
        ->assertSee('View drives')
        ->assertSee(BloodDrives::getUrl(panel: 'donor'))
        ->assertDontSee('Detailed drive address sentinel')
        ->assertDontSee('markWilling'.$drive->id)
        ->assertDontSee('withdrawWilling'.$drive->id);

    expect($user->donorAccount->willingDonors()->where('blood_drive_id', $drive->id)->exists())->toBe($alreadyWilling);
})->with([false, true]);

it('refreshes request and drive suggestions after closing the eligibility help modal', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = sepReadyDonor();
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $drive = BloodDrive::factory()->create();
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(Eligibility::class)
        ->assertSee('1 matching blood request needs donors.')
        ->assertSee('1 blood drive is upcoming or ongoing.')
        ->mountAction(TestAction::make('eligibilityHelp')->schemaComponent('donation-eligibility', schema: 'content'));
    $request->update(['published_at' => null]);
    $drive->update(['cancelled_at' => now(), 'cancelled_by' => $drive->created_by]);

    $page->unmountAction()
        ->assertDontSee('/donor/open-requests/'.$request->id)
        ->assertDontSee($drive->venue_name)
        ->assertDontSee('You can help')
        ->assertDontSee('View requests')
        ->assertDontSee('View drives')
        ->assertDontSee('Find a donation location');
});

it('keeps first donation guidance without personalized opportunities', function (): void {
    $user = RequestFixtures::donor('O');
    RequestFixtures::publishedRequest(RequestFixtures::support());
    BloodDrive::factory()->create();

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get(Eligibility::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('No completed donation recorded')
        ->assertSee('Staff will check that you can donate when you arrive.')
        ->assertDontSee('You can help')
        ->assertDontSee('View requests')
        ->assertDontSee('View drives');
});

it('shows the location empty state and withdraws consent on Account', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    (new AuditActionTypeSeeder)->run();
    $user = sepDonorWith();

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get(AccountContacts::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('aria-checked="false"', false)
        ->assertSee('Share your barangay to help blood banks find nearby donors (Optional).')
        ->assertSee(route('terms').'#part-b--data-privacy-notice')
        ->assertDontSee('during a donation appointment')
        ->assertDontSee('Nothing is being shared')
        ->assertSee('Deactivate donor access')
        ->assertDontSee('Your donor code');

    $consent = ConsentedLivetrackingDonorAcc::query()->create([
        'donor_acc_id' => $user->donorAccount->id,
        'consented_at' => now(),
    ]);

    $location = ConsentedDonorLiveBarangayLoc::query()->create([
        'consented_donor_acc_id' => $consent->id,
        'live_barangay_id' => RegisteredLocation::barangayId(),
    ]);

    $this->get(AccountContacts::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('aria-checked="true"', false)
        // A plain toggle (owner, 2026-11-07): the stored place is not shown.
        ->assertDontSee('Shared location (barangay)')
        ->assertSee('Your browser shares your location when you turn sharing on.');

    Livewire\Livewire::test(AccountContacts::class)
        ->callAction('withdraw-live-tracking-consent')
        ->assertNotified('Consent withdrawn')
        ->assertSee('aria-checked="false"', false)
        ->assertDontSee('Shared location (barangay)');

    $this->assertModelMissing($consent);
    $this->assertModelMissing($location);

    $this->get(AccountContacts::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('aria-checked="false"', false)
        ->assertDontSee('aria-checked="true"', false);
});

it('shows consent on without claiming a location is available before any report arrives', function (): void {
    $user = sepDonorWith();
    ConsentedLivetrackingDonorAcc::query()->create([
        'donor_acc_id' => $user->donorAccount->id,
        'consented_at' => now(),
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get(AccountContacts::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('aria-checked="true"', false)
        ->assertDontSee('No location shared yet')
        ->assertSee('Your browser shares your location when you turn sharing on.')
        ->assertDontSee('Location last updated');
});

it('shows the toggle on, and never a barangay, a time or another donors location, whenever the report was made', function (string $reportedAt, string $displayedAt): void {
    $this->travelTo('2026-10-22 12:00:00');
    $user = sepDonorWith();
    $consent = ConsentedLivetrackingDonorAcc::query()->create([
        'donor_acc_id' => $user->donorAccount->id,
        'consented_at' => now()->subYears(2),
    ]);
    $barangay = BarangayRegistered::query()->findOrFail(RegisteredLocation::barangayId());
    // A place of its own, so it cannot be mistaken for the home address the page shows elsewhere.
    $liveBarangay = BarangayRegistered::query()->create([
        'citymunicipality_id' => $barangay->citymunicipality_id,
        'name' => 'Donor live location private sentinel',
        'latitude' => 12.111111,
        'longitude' => 123.111111,
    ]);
    ConsentedDonorLiveBarangayLoc::query()->forceCreate([
        'consented_donor_acc_id' => $consent->id,
        'live_barangay_id' => $liveBarangay->id,
        'created_at' => $reportedAt,
        'updated_at' => $reportedAt,
    ]);
    $otherUser = sepDonorWith();
    $otherConsent = ConsentedLivetrackingDonorAcc::query()->create([
        'donor_acc_id' => $otherUser->donorAccount->id,
        'consented_at' => now(),
    ]);
    $otherBarangay = BarangayRegistered::query()->create([
        'citymunicipality_id' => $barangay->citymunicipality_id,
        'name' => 'Other donor private location sentinel',
        'latitude' => 12.345678,
        'longitude' => 123.456789,
    ]);
    ConsentedDonorLiveBarangayLoc::query()->create([
        'consented_donor_acc_id' => $otherConsent->id,
        'live_barangay_id' => $otherBarangay->id,
    ]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get(AccountContacts::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('aria-checked="true"', false)
        ->assertDontSee('Shared location (barangay)')
        ->assertDontSee('Donor live location private sentinel')
        ->assertDontSee($displayedAt)
        ->assertDontSee('No location shared yet')
        ->assertDontSee('Other donor private location sentinel');
})->with([
    'recent report' => ['2026-10-22 09:30:00', 'Oct 22, 2026 9:30 AM'],
    'old report' => ['2025-10-22 09:30:00', 'Oct 22, 2025 9:30 AM'],
]);

it('keeps consent and the stored location when withdrawal confirmation is cancelled', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = sepDonorWith();
    $consent = ConsentedLivetrackingDonorAcc::query()->create([
        'donor_acc_id' => $user->donorAccount->id,
        'consented_at' => now(),
    ]);
    $location = ConsentedDonorLiveBarangayLoc::query()->create([
        'consented_donor_acc_id' => $consent->id,
        'live_barangay_id' => RegisteredLocation::barangayId(),
    ]);
    $this->actingAs($user, 'donor');

    $page = Livewire\Livewire::test(AccountContacts::class)
        ->mountAction('withdraw-live-tracking-consent')
        ->assertActionMounted('withdraw-live-tracking-consent');

    expect($page->instance()->getMountedAction()->getModalDescription())
        ->toContain('Your recorded home barangay and donation records will not change.');

    $page->unmountAction()
        ->assertSee('aria-checked="true"', false)
        ->assertSee('Test Barangay, Ormoc City, Leyte')
        ->assertNotNotified();

    $this->assertModelExists($consent);
    $this->assertModelExists($location);
});

it('refreshes the consent status when it was withdrawn elsewhere during confirmation', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    $user = sepDonorWith();
    $consent = ConsentedLivetrackingDonorAcc::query()->create([
        'donor_acc_id' => $user->donorAccount->id,
        'consented_at' => now(),
    ]);
    $this->actingAs($user, 'donor');
    $page = Livewire\Livewire::test(AccountContacts::class)
        ->mountAction('withdraw-live-tracking-consent');
    $consent->delete();

    $page->instance()->callMountedAction();

    $page->call('$refresh')
        ->assertNotified('Consent is already off')
        ->assertSee('aria-checked="false"', false)
        ->assertDontSee('aria-checked="true"', false);

    $this->assertModelMissing($consent);
});

it('deactivates from Account and hides the action when suspended', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('donor'));
    (new AuditActionTypeSeeder)->run();
    $user = sepDonorWith();

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user))
        ->get(AccountContacts::getUrl(panel: 'donor'))
        ->assertOk()
        ->assertSee('Deactivate donor access')
        ->assertSee('Location sharing')
        ->assertDontSee('Eligibility');

    Livewire\Livewire::test(AccountContacts::class)
        ->callAction('deactivate-donor-access', ['current_password' => 'password'])
        ->assertNotified();

    expect($user->donorAccount->fresh()->active_status)->toBe(DonorAccountStatus::Deactivated);

    $audit = Audit::query()->whereHas('action', fn ($q) => $q->where('code', 'DONOR_ACCOUNT_DEACTIVATED'))->firstOrFail();
    expect((int) $audit->actor_id)->toBe($user->id);

    $this->get('/donor/home')->assertRedirect(route('filament.donor.pages.reactivate-account'));

    $suspended = sepDonorWith(activeStatus: 'SUSPENDED');
    $this->actingAs($suspended, 'donor');

    Livewire\Livewire::test(AccountContacts::class)
        ->assertDontSee('Deactivate donor access');
});

it('holds donor information, privacy and access pages behind the forced password gate', function (): void {
    $user = sepDonorWith(['require_pw_change' => true]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user));

    foreach ([Overview::class, Eligibility::class, LocationConsent::class, DonorAccess::class, History::class] as $page) {
        $response = $this->get($page::getUrl(panel: 'donor'));

        $response->assertRedirect();
        expect($response->headers->get('Location'))->toContain('profile');
    }
});

it('holds account contacts behind the forced password gate and keeps the gate focused', function (): void {
    $user = sepDonorWith(['require_pw_change' => true]);

    $this->actingAs($user, 'donor')
        ->withCookie('device_id', sepTrustDevice($user));

    $response = $this->get(AccountContacts::getUrl(panel: 'donor'));

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('profile');

    $this->get(route('filament.donor.auth.profile'))
        ->assertOk()
        ->assertDontSee(AccountContacts::getUrl(panel: 'donor'))
        ->assertDontSee('Location sharing')
        ->assertDontSee('Deactivate donor access');
});
