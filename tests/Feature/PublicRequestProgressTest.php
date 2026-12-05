<?php

use App\Actions\EditBloodRequestAction;
use App\Enums\BloodRequestStatus;
use App\Enums\DonationAttemptStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\AppAdminAccount;
use App\Models\Donor;
use App\Models\DonorAccount;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\RequestUnitTimeline;
use App\Models\User;
use App\Services\BloodRequests\DonorRequestRead;
use App\Services\BloodRequests\PublicRequestProgress;
use App\Support\MarkedQrCode;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\DonationAttemptTestSupport as Fixtures;
use Tests\Support\DonorRequestTestSupport as RequestFixtures;

/**
 * R7.4's public request tier, and the donor feed that reads from it.
 *
 * The tier exists to answer one question — "does this patient still need
 * help?" — for someone who has a reference and no account. So these tests are
 * mostly about what the answer must NOT contain: patient names, per-component
 * breakdowns, slot rows, timelines, the handling facility, and any field that
 * would identify which donor gave to which request. The counts are the part
 * that has to be right for the card to be worth showing at all.
 *
 * The signed-in donor's request details page has its own suite in
 * tests/Feature/Filament/DonorRequestDetailsTest.php.
 */
// --- The card's arithmetic ---

it('counts open slots, ongoing donations and ready units for a published request', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING', 'ON_SITE']);

    $card = app(PublicRequestProgress::class)->published($request->getKey());

    expect($card['donations_needed'])->toBe(2)
        ->and($card['donations_ongoing'])->toBe(0)
        ->and($card['units_ready'])->toBe(1)
        ->and($card['reference'])->toBe($request->getKey())
        ->and($card['status'])->toBe('Pending');
});

it('subtracts in-progress donations from the open slots still needed', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING', 'PENDING', 'PENDING']);

    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy);
    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingCheckup);

    $card = app(PublicRequestProgress::class)->published($request->getKey());

    expect($card['donations_needed'])->toBe(2)
        ->and($card['donations_ongoing'])->toBe(2);
});

it('treats every waiting stage as ongoing and every terminal status as finished', function (DonationAttemptStatus $status, bool $ongoing): void {
    // The five waiting stages are the open ones; DONATED/DEFERRED/both
    // cancellations are terminal. Pinned per status so a future enum addition
    // has to state which side of the card it lands on.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING']);
    RequestFixtures::attempt($request, $status);

    $card = app(PublicRequestProgress::class)->published($request->getKey());

    expect($card['donations_ongoing'])->toBe($ongoing ? 1 : 0)
        ->and($card['donations_needed'])->toBe($ongoing ? 0 : 1);
})->with([
    'waiting interview' => [DonationAttemptStatus::WaitingInterview, true],
    'waiting examination' => [DonationAttemptStatus::WaitingExamination, true],
    'waiting checkup' => [DonationAttemptStatus::WaitingCheckup, true],
    'waiting initial screening' => [DonationAttemptStatus::WaitingInitialScreening, true],
    'waiting phlebotomy' => [DonationAttemptStatus::WaitingPhlebotomy, true],
    'donated' => [DonationAttemptStatus::Donated, false],
    'deferred' => [DonationAttemptStatus::Deferred, false],
    'donor cancelled' => [DonationAttemptStatus::DonorCancelled, false],
    'blood bank cancelled' => [DonationAttemptStatus::BloodBankCancelled, false],
]);

it('floors the donations still needed at zero', function (): void {
    // An attempt is bound to the request, never to a slot (R4.1), so more donors
    // can be mid-visit than there are open slots. GREATEST(0, ...) is the
    // requirement's own guard; without it this reads as "minus one needed".
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING']);

    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy);
    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingInterview);
    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingCheckup);

    $card = app(PublicRequestProgress::class)->published($request->getKey());

    expect($card['donations_needed'])->toBe(0)
        ->and($card['donations_ongoing'])->toBe(3);
});

it('aggregates across components rather than breaking the card down by them', function (): void {
    // R7.4 forbids a per-component breakdown at this tier: the card is one
    // number per figure, summed over everything the request asks for.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING', 'ON_SITE', 'ON_SITE', 'ISSUED']);

    $card = app(PublicRequestProgress::class)->published($request->getKey());

    expect($card['donations_needed'])->toBe(2)
        ->and($card['units_ready'])->toBe(2);
});

it('counts only ON_SITE slots as ready, not in-transit or issued ones', function (): void {
    // R7.4: READY_FOR_PICKUP/IN_TRANSIT are not broken out in this compact view,
    // and issued units are excluded from the card entirely.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, [
        'ON_SITE',
        'IN_TRANSIT',
        'READY_FOR_PICKUP',
        'ISSUED',
        'SCREENING_UNIT',
        'TRANSFERRED_OUT_OF_SYS',
    ]);

    $card = app(PublicRequestProgress::class)->published($request->getKey());

    expect($card['units_ready'])->toBe(1)
        ->and($card['donations_needed'])->toBe(0);
});

// --- Who may see a request at all ---

it('404s an unknown reference and an unpublished one indistinguishably', function (): void {
    // R7.4: publication is the gate, and the public tier answers a specific
    // already-known reference rather than browsing. If these two answered
    // differently, the endpoint would confirm which references are real.
    $support = RequestFixtures::support();
    $unpublished = RequestFixtures::publishedRequest($support, ['PENDING'], published: false);

    $this->get('/requests/'.(string) Str::uuid())->assertNotFound();
    $this->get('/requests/'.$unpublished->getKey())->assertNotFound();
});

it('keeps serving a published reference after its status changes', function (): void {
    // A family holding the reference must see "Done", not a 404 that reads as
    // "this never existed" — the requirement keeps a known published reference
    // available across status changes.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['ON_SITE']);
    $request->update(['status' => 'DONE']);

    $this->get('/requests/'.$request->getKey())
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('request.status', 'Done')
            ->where('request.units_ready', 1));
});

it('serves the card to an anonymous visitor with no account', function (): void {
    // Asserted on the Inertia props rather than on rendered text: the page's
    // labels live in the React component, and this tier's payload is the prop
    // set. Checking the props is also what makes the privacy assertions below
    // meaningful — they read the same object the browser is handed.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);

    $this->get('/requests/'.$request->getKey())
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('request-progress')
            ->where('request.reference', $request->getKey())
            ->where('request.status', 'Pending')
            ->where('request.donations_needed', 2)
            ->where('request.donations_ongoing', 0)
            ->where('request.units_ready', 0)
            ->where('request.donations_total', 2)
            ->etc());
});

it('shows the total donations a request asks for: every slot that is not cancelled, whatever its stage (R7.4, R5.5, B136)', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'ON_SITE', 'ISSUED', 'CANCELLED']);

    $this->get('/requests/'.$request->getKey())
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('request.donations_total', 3)
            // The figures beside it are unchanged: only the open slot is still needed.
            ->where('request.donations_needed', 1)
            ->where('request.units_ready', 1)
            ->etc());
});

// --- What the payload must never carry ---

it('never exposes patient identity, slots, timelines or the handling facility', function (): void {
    // The privacy half of R7.4, asserted against sentinel values rather than
    // field names: a payload that renamed a column would still leak if the
    // value rode along.
    $support = RequestFixtures::support();
    $request = Fixtures::request($support->facility, $support->staff, 'O', 'POSITIVE', true);
    $request->update([
        'patient_name' => 'PatientGivenSentinel PatientMiddleSentinel PatientSurnameSentinel JrSentinel',
        // R5.1, R7.4: the physician who ordered it is as private as the patient.
        'physician' => 'PhysicianSentinel',
    ]);

    $otherFacility = Fixtures::facility('Handling Partner Bank');
    $slot = Fixtures::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::InTransit->value);
    $slot->update(['handling_bsf_verified_id' => $otherFacility->getKey()]);
    Fixtures::requestUnit($request, 'PACKED_RBC', RequestUnitStatus::OnSite->value);

    RequestUnitTimeline::query()->create([
        'request_unit_id' => $slot->getKey(),
        'action' => RequestUnitAction::SentForTransit,
        'description' => 'privateSlotTimelineSentinel',
        'recorded_by' => $support->staff->getKey(),
        'occured_at' => now(),
    ]);

    $attempt = RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy, ['outcome_notes' => 'privateOutcomeSentinel']);
    $attempt->update(['blood_pressure_mmhg' => 'privateVitalsSentinel']);

    $props = RequestFixtures::pageProps($this->get('/requests/'.$request->getKey())->assertOk()->getContent());

    foreach ([
        'PatientSurnameSentinel', 'PatientGivenSentinel', 'PatientMiddleSentinel', 'JrSentinel', 'PhysicianSentinel',
        'WHOLE_BLOOD', 'PACKED_RBC', 'IN_TRANSIT',
        'privateOutcomeSentinel', 'privateVitalsSentinel',
        'privateSlotTimelineSentinel',
        // Column names too: a rename would not stop a value riding along, but a
        // payload that suddenly *has* these fields is the regression worth
        // catching even if every fixture value is benign.
        'patient', 'physician', 'slot', 'handling_bsf', 'component', 'timeline', 'request_unit',
    ] as $sentinel) {
        expect(json_encode($props))->not->toContain($sentinel);
    }
    expect(json_encode([$props['request'], $props['details']]))->not->toContain('Handling Partner Bank');

    // The exact key set, so the check above cannot pass merely because the
    // values were renamed out of reach. Unordered: key order is not the contract.
    expect(array_keys($props['request']))->toEqualCanonicalizing([
        'reference', 'status', 'donations_needed', 'donations_ongoing', 'units_ready', 'donations_total',
    ]);
});

it('never exposes any donor identity or per-donor outcome', function (): void {
    // R7.4 replaces per-donor outcome notification with this aggregate. A
    // donor's name, code, or own attempt status must not appear, or the card
    // would become the per-donor disclosure it was specified to avoid.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING']);

    $profile = Profile::factory()->create();
    $donor = Donor::factory()->create(['profile_id' => $profile->id]);
    $donor->update(['blood_type' => 'O', 'rh_factor' => 'POSITIVE']);

    $account = DonorAccount::factory()->create([
        'id' => (string) Str::uuid(),
        'user_id' => User::factory()->create(['profile_id' => $profile->id])->id,
        'active_status' => 'ACTIVE',
        'created_by' => null, 'updated_by' => null,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    RequestFixtures::attempt($request, DonationAttemptStatus::Donated, ['donor_id' => $donor->id]);

    // Asserted against the payload rather than the whole HTML: a bare donor id
    // is a short integer that occurs incidentally in markup, so searching the
    // rendered document would either fail for the wrong reason or pass by luck.
    // The props are the disclosure surface. The donor account's UUID is the
    // strongest probe available — a long random string that could not appear by
    // coincidence, and is the same code R8.1 prints on a donor's QR.
    $props = RequestFixtures::pageProps($this->get('/requests/'.$request->getKey())->assertOk()->getContent());

    expect(json_encode($props))
        ->not->toContain($account->id)
        ->not->toContain('DONATED')
        ->not->toContain('donor');

    // The donor's own attempt is terminal, so it is not counted as ongoing:
    // reading it off the card would be this donor's individual outcome, which is
    // precisely the per-donor disclosure R7.4 replaces. Both open slots still
    // read as needed, since that completed donation resolved into no slot.
    expect(app(PublicRequestProgress::class)->published($request->getKey()))
        ->toMatchArray(['donations_ongoing' => 0, 'donations_needed' => 2]);
});

it('shows a terminal-status request as still published rather than hiding it', function (): void {
    // Both cancelled and units-on-site requests stay in the public tier: the
    // reference keeps answering, because the question a family asks is "is this
    // over yet", and a 404 cannot answer that.
    $support = RequestFixtures::support();

    foreach (['CANCELLED', 'UNITS_ON_SITE'] as $status) {
        $request = RequestFixtures::publishedRequest($support, ['PENDING']);
        $request->update(['status' => $status]);

        $this->get('/requests/'.$request->getKey())->assertOk();
    }
});

// --- The donor feed ---

it('leaves a suspended facility\'s request out of the donor list, though a direct link still opens it (R3.1)', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);

    $this->get('/donor/open-requests')->assertOk()->assertSee('/donor/open-requests/'.$request->id, false);

    $support->facility->newQuery()->whereKey($support->facility->id)->update(['status' => 'SUSPENDED']);

    $this->get('/donor/open-requests')->assertOk()->assertDontSee('/donor/open-requests/'.$request->id, false);
    $this->get('/donor/home')->assertOk()->assertDontSee('/donor/open-requests/'.$request->id, false);
    $this->get('/donor/open-requests/'.$request->getKey())->assertOk();
});

it('keeps anonymous request data identical for signed-in donor facility and administrator roles', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support);
    $request->update(['is_emergency' => true]);
    $anonymous = RequestFixtures::pageProps($this->get('/requests/'.$request->id)->assertOk()->getContent());
    $donor = RequestFixtures::donor('O');
    $administrator = User::factory()->create();
    AppAdminAccount::create(['user_id' => $administrator->id]);
    $facilityUser = $support->staff->user;

    foreach ([[$donor, 'donor'], [$facilityUser, 'facility'], [$administrator, 'web']] as [$user, $guard]) {
        $props = RequestFixtures::pageProps($this->actingAs($user, $guard)->get('/requests/'.$request->id)->assertOk()->getContent());
        expect($props['request'])->toBe($anonymous['request']);
        expect($props['qr'])->toBe($anonymous['qr']);
    }
});

it('moves a request marked as an emergency to the front of the pages, with no notification and no status change (B61)', function (): void {
    $support = RequestFixtures::support();
    $requests = collect();
    for ($index = 0; $index < 11; $index++) {
        $request = RequestFixtures::publishedRequest($support);
        $request->update(['requested_at' => now()->subDays(20 - $index)]);
        $requests->push($request);
    }
    $notifications = Notification::count();
    $newest = $requests->last();
    app(EditBloodRequestAction::class)->handle($newest, $support->staff, ['is_emergency' => true]);
    $user = RequestFixtures::donor('O');
    $this->actingAs($user, 'donor')->withCookie('device_id', 'feed-device-'.$user->id);
    // The emergency leads the first page and pushes the tenth-oldest request onto the second.
    $this->get('/donor/open-requests')->assertOk()
        ->assertSee('/donor/open-requests/'.$newest->id, false)
        ->assertSee('/donor/open-requests/'.$requests->first()->id, false)
        ->assertDontSee('/donor/open-requests/'.$requests[9]->id, false);
    $this->get('/donor/open-requests?page=2')->assertOk()
        ->assertSee('/donor/open-requests/'.$requests[9]->id, false)
        ->assertDontSee('/donor/open-requests/'.$newest->id, false);
    expect(Notification::count())->toBe($notifications);
    expect($newest->fresh()->status)->toBe(BloodRequestStatus::Pending);
});

it('lists published pending requests matching the donors blood type and rh', function (): void {
    $support = RequestFixtures::support();
    $match = RequestFixtures::publishedRequest($support, ['PENDING'], 'O', 'POSITIVE');
    $otherType = RequestFixtures::publishedRequest($support, ['PENDING'], 'A', 'POSITIVE');
    $otherRh = RequestFixtures::publishedRequest($support, ['PENDING'], 'O', 'NEGATIVE');

    $donor = RequestFixtures::donor('O', 'POSITIVE');

    $references = app(DonorRequestRead::class)->feedFor($donor)->pluck('reference')->all();

    expect($references)->toContain($match->getKey())
        ->and($references)->not->toContain($otherType->getKey())
        ->and($references)->not->toContain($otherRh->getKey());
});

it('lists every published pending request for an untyped donor', function (): void {
    // Compatibility cannot be evaluated in either direction for a donor with no
    // recorded type, so they see the whole published set rather than a
    // confidently wrong subset.
    $support = RequestFixtures::support();
    $a = RequestFixtures::publishedRequest($support, ['PENDING'], 'A', 'NEGATIVE');
    $o = RequestFixtures::publishedRequest($support, ['PENDING'], 'O', 'POSITIVE');

    $references = app(DonorRequestRead::class)->feedFor(RequestFixtures::donor(null, null))->pluck('reference')->all();

    expect($references)->toContain($a->getKey())
        ->and($references)->toContain($o->getKey());
});

it('drops a request from the feed once it is no longer pending, and restores it on a rejected crossmatch', function (): void {
    // The feed is built from the request's status column, which is what makes
    // R7.4's "reappearing" requirement fall out for free: a crossmatch
    // rejection returns the slot to PENDING, and if the request goes with it,
    // the request is in the feed again without any separate reinstatement.
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING']);
    $donor = RequestFixtures::donor('O', 'POSITIVE');
    $progress = app(DonorRequestRead::class);

    expect($progress->feedFor($donor)->pluck('reference')->all())->toContain($request->getKey());

    // Neither a request whose slots all have a unit nor one whose units are on site needs anything from donors.
    foreach (['UNITS_ASSIGNED', 'UNITS_ON_SITE'] as $status) {
        $request->update(['status' => $status]);
        expect($progress->feedFor($donor)->pluck('reference')->all())->not->toContain($request->getKey());
    }

    // Crossmatch rejects the unit: the slot reopens, and with it the request.
    $request->units()->update(['status' => RequestUnitStatus::Pending->value]);
    $request->update(['status' => 'PENDING']);

    expect($progress->feedFor($donor)->pluck('reference')->all())->toContain($request->getKey());
});

it('keeps unpublished requests out of the feed even when the type matches', function (): void {
    $support = RequestFixtures::support();
    $unpublished = RequestFixtures::publishedRequest($support, ['PENDING'], published: false);
    $published = RequestFixtures::publishedRequest($support, ['PENDING'], published: true);

    $references = app(DonorRequestRead::class)->feedFor(RequestFixtures::donor('O', 'POSITIVE'))->pluck('reference')->all();

    expect($references)->not->toContain($unpublished->getKey())
        ->and($references)->toContain($published->getKey());
});

it('limits donor feed rows to approved context and aggregate progress', function (): void {
    $support = RequestFixtures::support();
    // One slot resolves and names a handling facility; the other stays open and
    // is the one an in-progress donation is working toward. By primary key
    // rather than limit(1), which MySQL ignores on UPDATE.
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING', 'PENDING'], 'O', 'POSITIVE');
    $request->units()->orderBy('id')->firstOrFail()->update([
        'status' => 'ON_SITE',
        'handling_bsf_verified_id' => Fixtures::facility('Secret Partner')->getKey(),
    ]);
    RequestFixtures::attempt($request, DonationAttemptStatus::WaitingPhlebotomy);

    $row = app(DonorRequestRead::class)->feedFor(RequestFixtures::donor('O', 'POSITIVE'))->first();

    // `->through()` returns arrays, so the row is the payload itself — and
    // asserting the exact key set is the point: one extra key here would be a
    // field this tier should not be carrying.
    // Unordered: key order is not the contract.
    expect(array_keys($row))->toEqualCanonicalizing([
        'reference', 'status', 'donations_needed', 'donations_ongoing', 'units_ready', 'donations_total',
        'blood_type', 'rh_factor', 'is_emergency', 'requesting_facility', 'requesting_facility_slug',
        'requesting_facility_accepts_donations', 'requesting_facility_logo_url', 'requesting_facility_initials',
    ])
        ->and($row['blood_type'])->toBe('O')
        ->and($row['rh_factor'])->toBe('POSITIVE')
        ->and($row['donations_needed'])->toBe(1)
        ->and($row['donations_ongoing'])->toBe(1)
        ->and($row['units_ready'])->toBe(1)
        ->and($row['requesting_facility_accepts_donations'])->toBeTrue();
});

// --- Gates on the feed page ---

it('serves the feed page to an eligible active donor', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING', 'PENDING'], 'O', 'POSITIVE');
    $donor = RequestFixtures::donor('O', 'POSITIVE');

    $this->actingAs($donor, 'donor')
        ->withCookie('device_id', 'feed-device-'.$donor->id)
        ->get('/donor/open-requests')
        ->assertOk()
        ->assertSee('Open requests')
        ->assertSee('still needed');
});

// --- Scanning ---

it('resolves the reference from the QR rendered on the public page', function (): void {
    $support = RequestFixtures::support();
    $request = RequestFixtures::publishedRequest($support, ['PENDING']);

    // The page must actually ship a code, or the walk-in scenario R8.1
    // describes does not work — the SVG lives in the props, since Inertia
    // client-renders the page. The code must encode this reference and no
    // other value; an SVG of anything else would defeat the scan.
    $props = RequestFixtures::pageProps($this->get('/requests/'.$request->getKey())->assertOk()->getContent());

    expect($props['qr'])->toBe(MarkedQrCode::svg($request->getKey()), 'The page ships the QR encoding exactly this reference')
        ->and($props['qr'])->not->toBe(MarkedQrCode::svg('00000000-0000-4000-8000-000000000000'))
        ->and($props['qr'])->toContain('<svg')
        ->and($props['qr'])->toContain('<image')
        ->and($props['request']['reference'])->toBe($request->getKey());
});
