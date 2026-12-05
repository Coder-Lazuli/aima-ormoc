<?php

use App\Enums\DonationAttemptStatus;
use App\Enums\RequestUnitAction;
use App\Filament\Donor\Resources\OpenRequests\Pages\ViewOpenRequest;
use App\Models\BarangayRegistered;
use App\Models\BsfContact;
use App\Models\BsfVerified;
use App\Models\ConsentedDonorLiveBarangayLoc;
use App\Models\ConsentedLivetrackingDonorAcc;
use App\Models\DonationAttempt;
use App\Models\Notification;
use App\Models\RequestUnitTimeline;
use App\Services\Donors\DonorSelfServiceRead;
use App\Services\PublicFacilityRead;
use Database\Factories\RegisteredLocation;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Tests\Support\DonationAttemptTestSupport as Fixtures;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

/**
 * The signed-in donor's request details page.
 *
 * This is the wider of R7.4's two request tiers. The anonymous tier gets one
 * card of aggregate progress; the donor gets the blood type, the requesting
 * facility, the emergency flag and somewhere to go. The page still answers the
 * same question — does this request still need help — so the tests are mostly
 * about what the donor must be able to work out, and about what must not
 * travel with them: no patient identity, no slot rows, no component
 * breakdown, no handling facility and no individual donation outcome.
 *
 * The anonymous tier's own rules live in tests/Feature/PublicRequestProgressTest.php.
 */
it('keeps the reference beside blood bank donation guidance and active donation locations', function (): void {
    $support = RequestFixtures::support();
    $support->facility->newQuery()->whereKey($support->facility->getKey())->update(['kind' => 'BLOOD_STATION']);
    DB::table('blood_service_facilities')->where('id', $support->facility->bsf_id)->update(['display_name' => 'Ormoc Public Bank Requesting Facility with a Very Long Community Hospital Name']);
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $request->update(['is_emergency' => true]);
    $bank = Fixtures::facility('Donation Destination Bank for Ormoc and Surrounding Communities with a Very Long Name');
    $bank->newQuery()->whereKey($bank->getKey())->update([
        'complete_address' => '123 Donation Street',
        'donation_days_and_hrs' => [['day' => 'Monday', 'is_24h' => false, 'open' => '09:00', 'close' => '15:00']],
        'work_days_and_hrs' => [['day' => 'Tuesday', 'is_24h' => true]],
    ]);
    BsfVerified::factory()->bloodBank()->create(['display_name' => 'Suspended Bank', 'status' => 'SUSPENDED']);
    BsfVerified::factory()->bloodBank()->create(['display_name' => 'Decommissioned Bank', 'status' => 'DECOMMISSIONED']);
    $donor = RequestFixtures::donor('O');
    $attempts = DonationAttempt::count();
    $notifications = Notification::count();

    $response = $this->actingAs($donor, 'donor')->withCookie('device_id', 'feed-device-'.$donor->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('2 donations still needed')
        ->assertDontSee('Find a blood bank')
        ->assertSee('Ormoc Public Bank')
        ->assertSee('Suggested donation locations')
        ->assertDontSee('You have a donation visit underway')
        ->assertSee('Donation Destination Bank')
        ->assertSee('Monday')
        ->assertSee('09:00')
        ->assertSee('123 Donation Street')
        ->assertSee('View location')
        ->assertSee($request->getKey())
        ->assertSee('Request QR')
        ->assertSee('Request reference')
        ->assertSee('Reference copied.')
        ->assertDontSee('@js(')
        ->assertDontSee('Suspended Bank')
        ->assertDontSee('Decommissioned Bank')
        ->assertDontSee('Donation location: Ormoc Public Bank')
        ->assertDontSee('Tuesday');

    $public = RequestFixtures::pageProps($this->get('/requests/'.$request->id)->assertOk()->getContent());
    $response->assertSee($public['qr'], false);

    expect(substr_count($response->getContent(), '123 Donation Street'))->toBe(1);

    expect(DonationAttempt::count())->toBe($attempts);
    expect(Notification::count())->toBe($notifications);
});

it('refreshes donor guidance when emergency and request status change', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING']);
    $donor = RequestFixtures::donor('O');
    $this->actingAs($donor, 'donor');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('donor'));
    $view = Livewire\Livewire::test(ViewOpenRequest::class, ['record' => $request->getKey()])
        ->assertSee('1 donation still needed')
        ->assertDontSee('Marked as emergency by the requesting facility');

    $request->update(['is_emergency' => true]);
    $view->call('$refresh')->assertSee('Emergency')
        ->assertDontSee('Marked as emergency by the requesting facility');
    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy);
    $view->call('$refresh')
        ->assertSee('0 donations still needed');

    foreach (['UNITS_ON_SITE' => 'Units on site', 'DONE' => 'Done', 'CANCELLED' => 'Cancelled'] as $status => $label) {
        $request->update(['status' => $status, 'is_emergency' => false]);
        $view->call('$refresh')->assertSee($label)
            ->assertDontSee('Browse blood banks')
            ->assertDontSee('Find a blood bank')
            ->assertDontSee('How to help')
            ->assertDontSee('Marked as emergency by the requesting facility');
    }
});

it('shows donor profile restrictions instead of an invitation to begin another visit', function (string $state): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $user = RequestFixtures::donor('O');
    $donor = $user->donor()->firstOrFail();
    if ($state === 'deferred') {
        $donor->update(['deferral_status' => 'INDEFINITE']);
    } elseif ($state === 'waiting') {
        $donor->update(['deferral_status' => 'TEMPORARY', 'deferred_until' => now()->addDays(7)]);
    } else {
        DonationAttempt::factory()->create(['donor_id' => $donor->id, 'request_id' => null, 'status' => DonationAttemptStatus::WaitingPhlebotomy]);
    }

    $response = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee($state === 'current visit' ? 'Your donor account' : 'Your donor profile')
        ->assertSee($state === 'deferred' ? 'Currently deferred' : ($state === 'waiting' ? 'Return for screening from' : 'You have a donation visit underway'))
        ->assertSee($request->getKey())
        ->assertDontSee('Before you go')
        ->assertDontSee('How to help');

    if ($state === 'current visit') {
        $response->assertSeeInOrder(['Your donor account', 'You have a donation visit underway', 'View my visit', 'O+ requested'])
            ->assertDontSee('Your visit is in progress');
    }
})->with(['deferred', 'waiting', 'current visit']);

it('keeps unavailable requester and donation location information honest', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $support->facility->newQuery()->whereKey($support->facility->id)->update(['status' => 'SUSPENDED']);
    $bank = BsfVerified::factory()->bloodBank()->create([
        'display_name' => 'Bank with missing location information',
        'complete_address' => '', 'latitude' => 0, 'longitude' => 0,
        'donation_days_and_hrs' => null,
    ]);
    $user = RequestFixtures::donor(null, null);
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);
    $this->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('Requesting facility unavailable')
        ->assertDontSee('Requesting facility details')
        ->assertSee('Donation hours unavailable. Check with the blood bank before travelling.')
        ->assertSee('Address unavailable')
        ->assertSee('Location unavailable')
        ->assertDontSee('View location');

    $bank->newQuery()->whereKey($bank->id)->update(['status' => 'DECOMMISSIONED']);
    $this->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('No donation locations are listed right now. Check again before travelling.')
        ->assertSee($request->getKey());
});

it('identifies a blood bank requester in the section description', function (): void {
    // R3.1: donation hours and donation collection belong to a blood bank and
    // not to a blood station. A donor who cannot tell which of the two raised
    // the request cannot tell whether they can give blood there.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('Ormoc Public Bank')
        ->assertDontSee('also takes donations');
});

it('identifies a station requester without a duplicate requester block', function (): void {
    $support = RequestFixtures::support();
    $support->facility->newQuery()->whereKey($support->facility->getKey())->update(['kind' => 'BLOOD_STATION']);
    $request = RequestFixtures::publishedRequest($support);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('Ormoc Public Bank')
        ->assertDontSee('Donations are taken at a blood bank')
        ->assertDontSee('also takes donations');
});

it('labels an unavailable requesting facility without a link or kind', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $support->facility->newQuery()->whereKey($support->facility->id)->update(['status' => 'SUSPENDED']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('Requesting facility unavailable')
        ->assertDontSee('Requesting facility details')
        ->assertDontSee('also takes donations')
        ->assertDontSee('Donations are taken at a blood bank');
});

it('marks the requesting facility when it is also a donation location', function (): void {
    // The same facility raised the request and takes donations. Listing it as
    // an anonymous donation location as well would read as two places.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('Ormoc Public Bank')
        ->assertSee('Raised this request');
});

it('keeps the list card and home card layout unchanged', function (): void {
    // The characterisation joins the shared card so the list and the detail
    // page cannot disagree. The list's own layout does not change.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests')->assertOk()
        ->assertSee('Ormoc Public Bank')
        ->assertSee('2 donations still needed')
        ->assertDontSee('also takes donations')
        ->assertDontSee('Raised this request');
});

it('shows the public contact details of each donation location', function (): void {
    // R3.7 puts a facility's contacts on its public display so a donor can
    // reach it. The page told the donor to check with the blood bank before
    // travelling and gave them nothing to check with.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $bank = Fixtures::facility('Contact Bank');
    BsfContact::factory()->create(['bsf_verified_id' => $bank->getKey(), 'contact' => 'bank@example.com']);
    BsfContact::factory()->phoneNumber()->create(['bsf_verified_id' => $bank->getKey(), 'contact' => '09171234567']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('bank@example.com')
        ->assertSee('09171234567');
});

it('omits unverified and non contact kinds from donation locations', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $bank = Fixtures::facility('Half Public Bank');
    BsfContact::factory()->create(['bsf_verified_id' => $bank->getKey(), 'contact' => 'unverified@example.com', 'verified_at' => null]);
    BsfContact::factory()->create(['bsf_verified_id' => $bank->getKey(), 'contact' => 'kindless@example.com', 'kind' => null]);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertDontSee('unverified@example.com')
        ->assertDontSee('kindless@example.com');
});

it('shows no contact line for a facility without public contacts', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('Ormoc Public Bank')
        ->assertDontSee('Email:')
        ->assertDontSee('Phone number:');
});

it('leaves the public facility pages unchanged', function (): void {
    $bank = Fixtures::facility('Public Page Bank');
    BsfContact::factory()->create(['bsf_verified_id' => $bank->getKey(), 'contact' => 'public@example.com']);

    $this->get('/facilities')->assertOk()->assertSee('Public Page Bank');
    $this->get('/facilities/'.$bank->slug)->assertOk()->assertSee('public@example.com');
});

it('orders donation locations by approximate distance from the donor home barangay', function (): void {
    // The alphabetical order puts the distant bank first, so a page that only
    // re-sorted by name would fail this.
    $support = RequestFixtures::support();
    $support->facility->newQuery()->whereKey($support->facility->getKey())->update(['kind' => 'BLOOD_STATION']);
    $request = RequestFixtures::publishedRequest($support);
    Fixtures::facility('ZZZ Nearby Bank');
    $distant = Fixtures::facility('AAA Distant Bank');
    $distant->newQuery()->whereKey($distant->getKey())->update(['latitude' => 11.1000, 'longitude' => 124.7000]);
    $user = RequestFixtures::donor('O');

    $response = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk();

    $response->assertSeeInOrder(['ZZZ Nearby Bank', 'AAA Distant Bank']);
    $response->assertSee('14.39 km (approximate');
});

it('shows no distance for a donor whose home barangay has no coordinates', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $user = RequestFixtures::donor('O');
    $user->profile->barangay->update(['latitude' => 0, 'longitude' => 0]);

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('Ormoc Public Bank')
        ->assertDontSee('km (approximate');
});

it('uses alphabetical alternatives for a station requester without donor coordinates', function (): void {
    $support = RequestFixtures::support();
    $support->facility->newQuery()->whereKey($support->facility->getKey())->update(['kind' => 'BLOOD_STATION']);
    $request = RequestFixtures::publishedRequest($support);
    Fixtures::facility('ZZZ Alternative');
    Fixtures::facility('AAA Alternative');
    $user = RequestFixtures::donor('O');
    $user->profile->barangay->update(['latitude' => 0, 'longitude' => 0]);

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSeeInOrder(['AAA Alternative', 'ZZZ Alternative'])
        ->assertDontSee('Raised this request');
});

it('omits the distance for a facility without coordinates', function (): void {
    $support = RequestFixtures::support();
    $support->facility->newQuery()->whereKey($support->facility->getKey())->update(['kind' => 'BLOOD_STATION']);
    $request = RequestFixtures::publishedRequest($support);
    $pinned = Fixtures::facility('AAA Pinned Bank');
    $pinned->newQuery()->whereKey($pinned->getKey())->update(['latitude' => 11.1000, 'longitude' => 124.7000]);
    $unpinned = Fixtures::facility('BBB Unpinned Bank');
    $unpinned->newQuery()->whereKey($unpinned->getKey())->update(['latitude' => 0, 'longitude' => 0]);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('BBB Unpinned Bank')
        ->assertSee('14.39 km (approximate')
        ->assertDontSee('0.00 km');
});

it('never reads the donor live tracking location', function (): void {
    // A consented live location points somewhere else entirely. The distance
    // on this page comes from the donor's home barangay, so the live pin must
    // not move the numbers.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $distant = Fixtures::facility('AAA Distant Bank');
    $distant->newQuery()->whereKey($distant->getKey())->update(['latitude' => 11.1000, 'longitude' => 124.7000]);
    $user = RequestFixtures::donor('O');

    $live = BarangayRegistered::create([
        'citymunicipality_id' => RegisteredLocation::cityId(),
        'name' => 'Live Pin Barangay',
        'latitude' => 10.5000,
        'longitude' => 124.0000,
        'created_at' => now(),
    ]);
    $consent = ConsentedLivetrackingDonorAcc::create([
        'donor_acc_id' => $user->donorAccount->getKey(),
        'consented_at' => now(),
    ]);
    ConsentedDonorLiveBarangayLoc::create([
        'consented_donor_acc_id' => $consent->getKey(),
        'live_barangay_id' => $live->getKey(),
    ]);

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('14.39 km')
        ->assertDontSee('87.19 km');
});

it('leads the request page with the blood type the status and the donations still needed', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSeeInOrder(['O+ requested', 'Ormoc Public Bank', '2 donations still needed', 'Status', 'Pending', 'Donations ongoing', 'Units ready'])
        ->assertDontSee('O+ blood requested');
});

it('shows the total donations the request asks for beside the figures that move (R7.4, R5.5, B136)', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING', 'ON_SITE']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSeeInOrder(['2 donations still needed', 'Total donations needed', '3', 'Donations ongoing', 'Units ready']);
});

it('explains aggregate counts in a read only modal without creating a visit or notification', function (): void {
    // The count spans every component the request asks for. Without saying so,
    // "2 donations still needed" beside "O+" reads as two units of O+.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('donor'));
    $attempts = DonationAttempt::count();
    $notifications = Notification::count();
    $request->update(['patient_name' => 'ModalPrivatePatientSentinel']);
    $view = Livewire\Livewire::test(ViewOpenRequest::class, ['record' => $request->getKey()]);

    $view->assertSee('2 donations still needed')
        ->assertDontSee('More donations needed after counting visits already underway.')
        ->assertActionExists(TestAction::make('countExplanation')->schemaComponent('request-summary', schema: 'infolist'), function (Action $action): bool {
            expect($action->getTooltip())->toBe('About these numbers');
            expect($action->getModalHeading())->toBe('About these numbers');

            return $action->getModalSubmitAction() === null;
        })
        ->mountAction(TestAction::make('countExplanation')->schemaComponent('request-summary', schema: 'infolist'))
        ->assertActionMounted(TestAction::make('countExplanation')->schemaComponent('request-summary', schema: 'infolist'))
        ->assertDispatched('sync-action-modals')
        ->assertSchemaExists('mountedActionSchema0')
        ->assertSchemaComponentExists('request-summary.donations_needed', schema: 'infolist', checkComponentUsing: fn (TextEntry $entry): bool => $entry->getState() === '2 donations still needed')
        ->assertSee('2 donations still needed');

    $modalContent = $view->instance()->getSchema('mountedActionSchema0')->toHtml();
    expect($modalContent)->toContain('More donations needed after counting visits already underway. This number can change.')
        ->toContain('Donor visits underway. A visit may end without a donation.')
        ->toContain('Blood units on site for this request.')
        ->toContain('These totals cover the whole request.')
        ->not->toContain('These counts cover every component')
        ->not->toContain('ModalPrivatePatientSentinel');
    $view->unmountAction()
        ->assertSee('2 donations still needed')
        ->assertActionExists(TestAction::make('requestingFacilityDetails')->schemaComponent('request-summary', schema: 'infolist'), function (Action $action) use ($support): bool {
            return $action->getUrl() === route('facilities.show', $support->facility->slug)
                && $action->shouldOpenUrlInNewTab();
        });

    expect(DonationAttempt::count())->toBe($attempts);
    expect(Notification::count())->toBe($notifications);
});

it('retains all progress counts across modal requests and refreshes actual progress changes', function (): void {
    $request = RequestFixtures::publishedRequest(RequestFixtures::support(), ['PENDING', 'PENDING', 'PENDING', 'ON_SITE']);
    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy);
    $this->actingAs(RequestFixtures::donor('O'), 'donor');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('donor'));
    $view = Livewire\Livewire::test(ViewOpenRequest::class, ['record' => $request->getKey()]);
    $expected = ['donations_needed' => '2 donations still needed', 'donations_ongoing' => 1, 'units_ready' => 1];
    $assertCounts = function (array $counts) use ($view): void {
        foreach ($counts as $entryName => $count) {
            $view->assertSchemaComponentExists('request-summary.'.$entryName, schema: 'infolist', checkComponentUsing: function (TextEntry $entry) use ($count): bool {
                expect($entry->getState())->toBe($count);

                return true;
            });
        }
    };

    $assertCounts($expected);
    $view->mountAction(TestAction::make('countExplanation')->schemaComponent('request-summary', schema: 'infolist'));
    $assertCounts($expected);
    $view->unmountAction();
    $assertCounts($expected);

    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy);
    $view->call('$refresh');
    $assertCounts(['donations_needed' => '1 donation still needed', 'donations_ongoing' => 2, 'units_ready' => 1]);
});

it('renders the request status as a native badge', function (string $status, string $label, string $color): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $request->update(['status' => $status]);
    $this->actingAs(RequestFixtures::donor('O'), 'donor');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('donor'));

    Livewire\Livewire::test(ViewOpenRequest::class, ['record' => $request->getKey()])
        ->assertSchemaComponentExists('request-summary.status', schema: 'infolist', checkComponentUsing: function (TextEntry $entry) use ($label, $color): bool {
            expect($entry->getState())->toBe($label);
            expect($entry->getColor($label))->toBe($color);

            return $entry->isBadge();
        });
})->with([
    'pending' => ['PENDING', 'Pending', 'warning'],
    'on site' => ['UNITS_ON_SITE', 'Units on site', 'info'],
    'done' => ['DONE', 'Done', 'success'],
    'cancelled' => ['CANCELLED', 'Cancelled', 'danger'],
]);

it('shows the negative blood type and singular remaining need', function (): void {
    $request = RequestFixtures::publishedRequest(RequestFixtures::support(), ['PENDING'], 'AB', 'NEGATIVE');
    $user = RequestFixtures::donor('AB', 'NEGATIVE');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('AB- requested')->assertSee('1 donation still needed');
});

it('opens the requester public details through an icon header action', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $this->actingAs(RequestFixtures::donor('O'), 'donor');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('donor'));

    Livewire\Livewire::test(ViewOpenRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible(TestAction::make('requestingFacilityDetails')->schemaComponent('request-summary'))
        ->assertActionExists(TestAction::make('requestingFacilityDetails')->schemaComponent('request-summary'), function (Action $action) use ($support): bool {
            expect($action->getUrl())->toBe(route('facilities.show', $support->facility->slug));
            expect($action->getTooltip())->toBe('Requesting facility details (opens in a new tab)');

            return $action->isIconButton() && $action->shouldOpenUrlInNewTab();
        });
});

it('places a concise emergency badge in the request header without explanatory paragraphs', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING']);
    $request->update(['is_emergency' => true]);
    $user = RequestFixtures::donor('O');

    $response = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('Emergency')
        ->assertSee('Ormoc Public Bank')
        ->assertDontSee('Marked as emergency by the requesting facility')
        ->assertDontSee('sets no deadline')
        ->assertDontSee('immediate benefit');

    $document = new DOMDocument;
    @$document->loadHTML($response->getContent());
    $badges = (new DOMXPath($document))->query('//header//*[contains(concat(" ", normalize-space(@class), " "), " fi-badge ") and normalize-space(.)="Emergency"]');
    expect($badges->length)->toBe(1);

    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('donor'));
    Livewire\Livewire::test(ViewOpenRequest::class, ['record' => $request->getKey()])
        ->assertSchemaComponentExists('request-summary.emergency-label', schema: 'infolist', checkComponentUsing: fn (Text $badge): bool => $badge->isBadge() && $badge->getColor() === 'danger');
});

it('shows no emergency wording for a regular request', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertDontSee('Emergency')
        ->assertDontSee('Marked as emergency')
        ->assertDontSee('sets no deadline');
});

it('shows each progress count once', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $content = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()->getContent();

    expect(substr_count($content, 'donations still needed'))->toBe(1)
        ->and(substr_count($content, 'Donations ongoing'))->toBe(1)
        ->and(substr_count($content, 'Units ready'))->toBe(1);
});

it('shows suggested locations without a redundant browse button', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $response = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk();

    $response->assertSee('Suggested donation locations')->assertDontSee('Find a blood bank');
    $response->assertDontSee('Browse blood banks');

    expect(substr_count($response->getContent(), 'href="#donation-locations"'))->toBe(0);
    $response->assertDontSee('These listings do not confirm acceptance toward this request or walk-in availability.');
});

it('retains zero need guidance without blood bank browsing controls', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING']);
    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertDontSee('Donations still needed')
        ->assertDontSee('Browse blood banks')
        ->assertDontSee('Find a blood bank');
});

it('retains closed request guidance without blood bank browsing controls', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'ON_SITE']);
    $request->update(['status' => 'DONE']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertDontSee('Donations still needed')
        ->assertDontSee('Browse blood banks')
        ->assertDontSee('Find a blood bank');
});

it('shows the remaining need once on the page', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $content = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()->getContent();

    expect(substr_count($content, '2 donations still needed'))->toBe(1);
});

it('tells the donor that no individual donation outcome is reported', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('You will not be told what happened to any individual donation')
        ->assertDontSee('Follow the request');
});

it('shows no booking or donation commitment control', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertDontSee('Book a visit')
        ->assertDontSee('Reserve')
        ->assertDontSee('Donate now')
        ->assertDontSee('Choose this location');
});

it('keeps the request reference in the side column on wide screens', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $content = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()->getContent();

    expect($content)->toContain('hidden xl:block')
        ->and($content)->toContain('xl:sticky');
});

it('moves the request reference above the donation locations on narrow screens', function (): void {
    // A donor who has chosen a location on a phone has to scroll back up for
    // the reference otherwise.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $content = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()->getContent();

    expect($content)->toContain('xl:hidden')
        ->and(strpos($content, 'id="request-reference-value-narrow"'))
        ->toBeLessThan(strpos($content, 'id="donation-locations"'));
});

it('keeps the copy control and the manual copy fallback', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()
        ->assertSee('Request reference')
        ->assertSee('Reference copied.')
        ->assertSee($request->getKey())
        ->assertSee('It does not book a donation or reserve a slot. Staff check the request at intake.')
        ->assertDontSee('This QR contains the permanent request reference only.')
        ->assertDontSee('Copy request reference')
        ->assertDontSee('type="text" readonly value=', false);
});

it('uses a copyable reference entry and gray information callout in each responsive presentation', function (string $placement): void {
    $request = RequestFixtures::publishedRequest(RequestFixtures::support());
    $this->actingAs(RequestFixtures::donor('O'), 'donor');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('donor'));
    $sectionKey = ($placement === 'narrow' ? 'request-summary.' : '').'request-reference-'.$placement;
    $entryKey = 'request-reference-value'.($placement === 'narrow' ? '-narrow' : '');

    Livewire\Livewire::test(ViewOpenRequest::class, ['record' => $request->getKey()])
        ->assertSchemaComponentExists($sectionKey.'.'.$entryKey, schema: 'infolist', checkComponentUsing: function (TextEntry $entry) use ($request): bool {
            expect($entry->getState())->toBe($request->getKey());
            expect($entry->getFontFamily($entry->getState()))->toBe(FontFamily::Mono);
            expect($entry->getCopyMessage($entry->getState()))->toBe('Reference copied.');

            return $entry->isCopyable($entry->getState());
        })
        ->assertSchemaComponentExists($sectionKey.'.reference-info', schema: 'infolist', checkComponentUsing: function (Callout $callout): bool {
            expect($callout->getDescription())->toBe('It does not book a donation or reserve a slot. Staff check the request at intake.');
            expect($callout->getIcon())->toBe(Heroicon::OutlinedInformationCircle);

            return $callout->getColor() === 'gray';
        });
})->with(['wide', 'narrow']);

it('shows the reference only once per breakpoint', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);
    $user = RequestFixtures::donor('O');

    $content = $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id)
        ->get('/donor/open-requests/'.$request->getKey())->assertOk()->getContent();

    expect(substr_count($content, 'id="request-reference-value"'))->toBe(1)
        ->and(substr_count($content, 'id="request-reference-value-narrow"'))->toBe(1)
        ->and(substr_count($content, 'Show request reference and QR'))->toBe(0)
        ->and(substr_count($content, 'Return to donation locations'))->toBe(0)
        ->and(substr_count($content, 'Back to request reference'))->toBe(0);
});

it('opens the nearest donation location and leaves the rest collapsed', function (): void {
    // The donor's first question is where to go. The nearest location should
    // not be behind a disclosure.
    $support = RequestFixtures::support();
    $support->facility->newQuery()->whereKey($support->facility->getKey())->update(['kind' => 'BLOOD_STATION']);
    $request = RequestFixtures::publishedRequest($support);
    $distant = Fixtures::facility('AAA Distant Bank');
    $distant->newQuery()->whereKey($distant->getKey())->update(['latitude' => 11.1000, 'longitude' => 124.7000]);
    Fixtures::facility('ZZZ Nearby Bank');
    $user = RequestFixtures::donor('O');

    $this->actingAs($user, 'donor');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('donor'));
    $nearby = BsfVerified::where('display_name', 'ZZZ Nearby Bank')->firstOrFail();
    Livewire\Livewire::test(ViewOpenRequest::class, ['record' => $request->getKey()])
        ->assertSchemaComponentExists('request-summary.donation-location-'.$nearby->slug, schema: 'infolist', checkComponentUsing: fn (Section $section): bool => $section->isCollapsible() && ! $section->isCollapsed())
        ->assertSchemaComponentExists('request-summary.donation-location-'.$distant->slug, schema: 'infolist', checkComponentUsing: fn (Section $section): bool => $section->isCollapsible() && $section->isCollapsed());
});

it('prioritizes the requesting bank exactly once while preserving alternative order', function (bool $hasCoordinates): void {
    $support = RequestFixtures::support();
    DB::table('blood_service_facilities')->where('id', $support->facility->bsf_id)->update(['display_name' => 'ZZZ Requester']);
    $support->facility->newQuery()->whereKey($support->facility->getKey())->update(['latitude' => 11.3, 'longitude' => 124.9]);
    $request = RequestFixtures::publishedRequest($support);
    $nearby = Fixtures::facility('AAA Alternative');
    $distant = Fixtures::facility('BBB Alternative');
    $distant->newQuery()->whereKey($distant->getKey())->update(['latitude' => 11.1, 'longitude' => 124.7]);
    $user = RequestFixtures::donor('O');
    if (! $hasCoordinates) {
        $user->profile->barangay->update(['latitude' => 0, 'longitude' => 0]);
    }
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);

    $content = $this->get('/donor/open-requests/'.$request->getKey())->assertOk()->getContent();
    $document = new DOMDocument;
    @$document->loadHTML($content);
    $headings = (new DOMXPath($document))->query('//*[@id="donation-locations"]//*[contains(concat(" ", normalize-space(@class), " "), " fi-section-header-heading ")]');
    expect(array_map(fn (DOMNode $node): string => trim($node->textContent), iterator_to_array($headings)))
        ->toBe(['Suggested donation locations', 'ZZZ Requester', 'AAA Alternative', 'BBB Alternative']);
    expect(substr_count($content, 'Raised this request'))->toBe(1);

    $origin = $hasCoordinates ? app(DonorSelfServiceRead::class)->homeCoordinates($user) : null;
    $sites = app(PublicFacilityRead::class)->donationSites($origin);
    expect(array_column($sites, 'name'))->toBe(['AAA Alternative', 'BBB Alternative', 'ZZZ Requester']);
})->with(['distance ordering' => true, 'alphabetical fallback' => false]);

it('provides map and public details actions in the bank section header', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $bank = $support->facility;
    $bank->newQuery()->whereKey($bank->getKey())->update(['latitude' => 0, 'longitude' => 0, 'complete_address' => '123 Donation Street']);
    $this->actingAs(RequestFixtures::donor('O'), 'donor');
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('donor'));
    $key = 'request-summary.donation-location-'.$bank->slug;

    $view = Livewire\Livewire::test(ViewOpenRequest::class, ['record' => $request->getKey()]);
    $view->assertActionExists(TestAction::make('viewLocation')->schemaComponent($key, schema: 'infolist'), function (Action $action): bool {
        expect($action->getUrl())->toBe('https://www.google.com/maps/search/?api=1&query=123%20Donation%20Street');
        expect($action->getTooltip())->toBe('View location (opens in a new tab)');

        return $action->isIconButton() && $action->shouldOpenUrlInNewTab();
    })->assertActionExists(TestAction::make('publicBloodBankDetails')->schemaComponent($key, schema: 'infolist'), function (Action $action) use ($bank): bool {
        expect($action->getUrl())->toBe(route('facilities.show', $bank->slug));
        expect($action->getTooltip())->toBe('Public blood bank details (opens in a new tab)');

        return $action->isIconButton() && $action->shouldOpenUrlInNewTab();
    });

    $bank->newQuery()->whereKey($bank->getKey())->update(['complete_address' => '']);
    $view->call('$refresh')->assertDontSee('View location');
});

it('omits patient, handling, component and individual donation information from donor responses', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'ON_SITE']);
    $request->update(['patient_name' => 'DonorPrivatePatientSentinel DonorPrivateSurnameSentinel', 'physician' => 'DonorPrivatePhysicianSentinel']);
    $privateFacility = BsfVerified::factory()->bloodBank()->create(['display_name' => 'PrivateHandlingFacilitySentinel', 'status' => 'SUSPENDED']);
    $slot = $request->units()->firstOrFail();
    $slot->update(['handling_bsf_verified_id' => $privateFacility->id]);
    RequestUnitTimeline::create([
        'request_unit_id' => $slot->id, 'action' => RequestUnitAction::SentForTransit,
        'description' => 'DonorPrivateTimelineSentinel', 'recorded_by' => $support->staff->id, 'occured_at' => now(),
    ]);
    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy, ['outcome_notes' => 'DonorPrivateOutcomeSentinel']);
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);
    foreach (['/donor/home', '/donor/open-requests', '/donor/open-requests/'.$request->getKey()] as $path) {
        $response = $this->get($path)->assertOk();
        foreach (['DonorPrivatePatientSentinel', 'DonorPrivateSurnameSentinel', 'DonorPrivatePhysicianSentinel', 'PrivateHandlingFacilitySentinel', 'DonorPrivateTimelineSentinel', 'DonorPrivateOutcomeSentinel', 'WHOLE_BLOOD', 'PACKED_RBC', 'handling_bsf_verified_id', 'patient_name'] as $private) {
            $response->assertDontSee($private);
        }
    }
});

it('keeps unpublished and incompatible request details out of donor access', function (): void {
    $support = RequestFixtures::support();
    $unpublished = RequestFixtures::publishedRequest($support, published: false);
    $incompatible = RequestFixtures::publishedRequest($support, bloodType: 'AB', rh: 'NEGATIVE');
    $donor = RequestFixtures::donor('O');
    $this->actingAs($donor, 'donor')->withCookie('device_id', 'feed-device-'.$donor->id);
    $this->get('/donor/open-requests/'.$unpublished->id)->assertNotFound();
    $this->get('/donor/open-requests/'.$incompatible->id)->assertNotFound();
});

it('escapes requesting facility names in donor request output', function (): void {
    $support = RequestFixtures::support();
    DB::table('blood_service_facilities')->where('id', $support->facility->bsf_id)->update(['display_name' => '<script>privateNameInjection()</script>']);
    $request = RequestFixtures::publishedRequest($support);
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);
    foreach (['/donor/home', '/donor/open-requests', '/donor/open-requests/'.$request->id] as $path) {
        $this->get($path)->assertOk()->assertSee('<script>privateNameInjection()</script>')
            ->assertDontSee('<script>privateNameInjection()</script>', false);
    }
});
