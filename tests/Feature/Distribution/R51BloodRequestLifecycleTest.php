<?php

use App\Actions\CreateBloodRequestAction;
use App\Actions\EditBloodRequestAction;
use App\Actions\PublishBloodRequestAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Enums\DonationAttemptStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Pages\NetworkStock;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestDisplay;
use App\Filament\Facility\Resources\BloodRequests\BloodRequestResource;
use App\Filament\Facility\Resources\BloodRequests\Pages\CreateBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\Pages\EditBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListNetworkBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Facility\Resources\BloodRequests\RelationManagers\UnitsRelationManager;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\Donors\DonorResource;
use App\Models\BloodRequest;
use App\Models\DonationAttempt;
use App\Models\FacilityPersonnel;
use App\Models\Notification;
use App\Models\UserTrustedDevice;
use App\Services\BloodRequests\RequestActionReasons;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Services\PatientDirectory;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.1 - recording a physician's blood request, and publishing it.
|
| A request is born private and becomes network-visible through exactly one
| one-way action. Everything asserted here is about the gates on that action
| and about the slots the create action produces, since R5.2 derives all slot
| state from events elsewhere.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

function requestForm(array $overrides = []): array
{
    return [
        'physician' => ppl('Dr. Lorna Reyes', physician: true),
        'patient' => ppat('Maria Dela Cruz'),
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'is_emergency' => false,
        'slots' => [
            ['component' => 'WHOLE_BLOOD', 'quantity' => 2],
        ],
        ...$overrides,
    ];
}

/** The edit form of a request, opened as the request's page links to it. */
function editRequestPage(BloodRequest $request): Testable
{
    return Livewire::withQueryParams(['request' => $request->getKey()])->test(EditBloodRequest::class);
}

it('creates the request private, with one slot per unit asked for', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    expect($request->status)->toBe(BloodRequestStatus::Pending)
        ->and($request->published_at)->toBeNull()
        ->and($request->published_by)->toBeNull()
        // R5.1: from_verified_bsf_id is a denormalized copy of the requesting
        // staff account's own facility, taken from the actor.
        ->and($request->from_verified_bsf_id)->toBe($this->bank->getKey())
        ->and($request->requested_by)->toBe($this->staff->getKey())
        ->and($request->from_unverified_bsf_id)->toBeNull();

    $slots = $request->units()->get();

    expect($slots)->toHaveCount(2)
        ->and($slots->every(fn($slot) => $slot->status === RequestUnitStatus::Pending))->toBeTrue()
        ->and($slots->every(fn($slot) => $slot->component === 'WHOLE_BLOOD'))->toBeTrue();
});

it('records a REQUEST_MADE entry for every slot it creates', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    foreach ($request->units as $slot) {
        expect($slot->timeline()->pluck('action')->all())->toBe([RequestUnitAction::RequestMade]);
    }
});

it('sums repeated lines of the same component into separate slots', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm([
        'slots' => [
            ['component' => 'WHOLE_BLOOD', 'quantity' => 1],
            ['component' => 'WHOLE_BLOOD', 'quantity' => 3],
            ['component' => 'PACKED_RBC', 'quantity' => 2],
        ],
    ]), $this->staff);

    expect($request->units()->count())->toBe(6)
        ->and($request->units()->where('component', 'WHOLE_BLOOD')->count())->toBe(4)
        ->and($request->units()->where('component', 'PACKED_RBC')->count())->toBe(2);
});

it('refuses a request that asks for no units', function (): void {
    expect(fn() => app(CreateBloodRequestAction::class)->handle(requestForm([
        'slots' => [],
    ]), $this->staff))
        ->toThrow(ValidationException::class);

    expect(BloodRequest::count())->toBe(0);
});

it('refuses a request with no patient, since every request is patient-directed', function (): void {
    expect(fn() => app(CreateBloodRequestAction::class)->handle(requestForm([
        'patient' => '',
    ]), $this->staff))
        ->toThrow(ValidationException::class);
});

it('publishes a pending request exactly once', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    $published = app(PublishBloodRequestAction::class)->handle($request, $this->staff);

    expect($published->published_at)->not->toBeNull()
        ->and($published->published_by)->toBe($this->staff->getKey())
        ->and($published->version)->toBe($request->version + 1);

    // R5.1: publishing is one-way. There is no un-publish, and a second
    // publish is refused rather than silently re-stamping published_at.
    expect(fn() => app(PublishBloodRequestAction::class)->handle($published, $this->staff))
        ->toThrow(ValidationException::class);
});

it('refuses to publish a request that is no longer pending', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    $request->update(['status' => BloodRequestStatus::Cancelled]);

    expect(fn() => app(PublishBloodRequestAction::class)->handle($request->refresh(), $this->staff))
        ->toThrow(ValidationException::class);
});

it('refuses to publish another facility\'s request', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');

    expect(fn() => app(PublishBloodRequestAction::class)->handle($request, $outsider))
        ->toThrow(ValidationException::class);

    expect($request->refresh()->published_at)->toBeNull();
});

it('refuses a stale publish rather than overwriting a newer version', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    expect(fn() => app(PublishBloodRequestAction::class)->handle($request, $this->staff, $request->version + 5))
        ->toThrow(ValidationException::class);
});

it('lets any staff account toggle the emergency flag in either direction, silently', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    $clerk = T::staff(T::user(T::profile('Clerk', 'Two')), $this->bank, 'STAFF');

    $on = app(EditBloodRequestAction::class)->handle($request, $clerk, ['is_emergency' => true]);
    $off = app(EditBloodRequestAction::class)->handle($on, $clerk, ['is_emergency' => false]);

    expect($on->is_emergency)->toBeTrue()
        ->and($off->is_emergency)->toBeFalse()
        // R6.2: is_emergency is presentation only and fires nothing itself.
        ->and(Notification::count())->toBe(0);
});

it('refuses to change the emergency flag of a request that is done or cancelled, and says so on the form (R5.1, B92)', function (string $status): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    DB::table('blood_requests')->where('id', $request->getKey())->update(['status' => $status]);

    expect(RequestActionReasons::emergency($request->fresh()))->not->toBeNull()
        ->and(fn() => app(EditBloodRequestAction::class)->handle($request->fresh(), $this->staff, ['is_emergency' => true]))
        ->toThrow(ValidationException::class);

    // The same value sent back changes nothing and is not refused: a form sends every field it holds.
    expect(app(EditBloodRequestAction::class)->handle($request->fresh(), $this->staff, ['is_emergency' => false])->version)->toBe($request->version);
})->with(['DONE', 'CANCELLED']);

it('refuses an edit from another facility', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    $outsider = T::staff(T::user(T::profile()), T::facility('Other Blood Bank'), 'ADMINISTRATOR');

    expect(fn() => app(EditBloodRequestAction::class)->handle($request, $outsider, ['is_emergency' => true]))
        ->toThrow(AuthorizationException::class);
});

it('lists a published request from another facility under Network Requests but not an unpublished one', function (): void {
    $theirs = T::request($this->bank, $this->staff);
    $theirsPublished = T::request($this->bank, $this->staff, published: true);

    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');

    $this->actingAs($outsider->user, 'facility');
    Filament::setTenant($otherBank);

    Livewire::test(ListNetworkBloodRequests::class)
        // R7.4: published_at IS NOT NULL is the whole of the network-wide rule.
        ->assertCanSeeTableRecords([$theirsPublished])
        ->assertCanNotSeeTableRecords([$theirs]);

    // R5.1: Our Requests is the facility's own, so another facility's published request is not in it.
    Livewire::test(ListBloodRequests::class)
        ->assertCanNotSeeTableRecords([$theirsPublished, $theirs]);
});

it('keeps the facility\'s own requests, published or not, out of Network Requests (R5.1)', function (): void {
    $private = T::request($this->bank, $this->staff);
    $published = T::request($this->bank, $this->staff, published: true);

    Livewire::test(ListBloodRequests::class)
        ->assertCanSeeTableRecords([$private, $published]);

    Livewire::test(ListNetworkBloodRequests::class)
        ->assertCanNotSeeTableRecords([$private, $published]);
});

it('serves Network Requests and another facility\'s published request through the panel (R5.1)', function (): void {
    $theirs = T::request($this->bank, $this->staff, published: true);

    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');
    $outsider->user->update(['termsconditions_consented' => true, 'require_pw_change' => false]);
    UserTrustedDevice::create([
        'user_id' => $outsider->user->id,
        'device_id' => $deviceId = (string) Str::uuid(),
        'platform' => 'WEB',
        'label' => 'Chrome on Windows',
        'trusted_at' => now(),
        'last_logged_in_at' => now(),
    ]);

    Auth::guard('facility')->login($outsider->user);

    // A real request: the network list must not be read as a request reference, and the sidebar
    // works out which list the request belongs to.
    $this->withCookie('device_id', $deviceId)->get("/facility/{$otherBank->slug}/blood-requests/network")->assertOk();
    $this->withCookie('device_id', $deviceId)->get("/facility/{$otherBank->slug}/blood-requests/{$theirs->getKey()}")->assertOk();
    $this->withCookie('device_id', $deviceId)->get("/facility/{$otherBank->slug}/blood-requests")->assertOk();
});

it('refuses a foreign unpublished request on its view page', function (): void {
    $theirs = T::request($this->bank, $this->staff);
    $theirsPublished = T::request($this->bank, $this->staff, published: true);

    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');

    $this->actingAs($outsider->user, 'facility');
    Filament::setTenant($otherBank);

    // canViewAny stays true: the panel exists precisely so other facilities
    // read published requests. What the foreign request is refused is read
    // access to the unpublished one, and any kind of write access to either.
    expect(BloodRequestResource::canViewAny())->toBeTrue()
        ->and($outsider->user->can('view', $theirs))->toBeFalse()
        ->and($outsider->user->can('view', $theirsPublished))->toBeTrue()
        ->and($outsider->user->can('publish', $theirsPublished))->toBeFalse()
        ->and($outsider->user->can('edit', $theirsPublished))->toBeFalse();
});

it('records a request through the form: one blood type choice, and only the component lines shown (R5.1)', function (): void {
    Livewire::test(CreateBloodRequest::class)
        // The form starts on the first blood type and one component line.
        ->assertFormSet(['blood_type' => 'A|POSITIVE', 'lines' => 1, 'component_1' => 'WHOLE_BLOOD', 'quantity_1' => 1])
        ->fillForm([
            'physician' => ppl('Dr. Lorna Reyes', physician: true),
            'patient' => ppat('Maria Dela Cruz'),
            'blood_type' => 'O|NEGATIVE',
            'lines' => 2,
            'component_1' => 'WHOLE_BLOOD',
            'quantity_1' => 2,
            'component_2' => 'PACKED_RBC',
            'quantity_2' => 1,
            // A line the browser took away still holds what was left in it.
            'component_3' => 'PLATELETS',
            'quantity_3' => 5,
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    $request = BloodRequest::query()->sole();

    expect($request->blood_type)->toBe('O')
        ->and($request->rh_factor)->toBe('NEGATIVE')
        ->and($request->units()->where('component', 'WHOLE_BLOOD')->count())->toBe(2)
        ->and($request->units()->where('component', 'PACKED_RBC')->count())->toBe(1)
        ->and($request->units()->count())->toBe(3);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertSuccessful();
});

it('refuses the create page to a suspended account', function (): void {
    $this->staff->update(['suspended' => true]);

    expect(BloodRequestResource::canCreate())->toBeFalse();
});

it('joins the emergency flag to the status of an open request, not its own column', function (): void {
    $regular = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    $emergency = app(CreateBloodRequestAction::class)->handle(requestForm([
        'physician' => ppl('Dr. Lorna Reyes', physician: true),
        'patient' => ppat('Maria Santos'),
        'is_emergency' => true,
    ]), $this->staff);

    // R5.1: is_emergency is presentation and prioritization only, so it rides
    // with the type in the notation a bag label already uses.
    Livewire::test(ListBloodRequests::class)
        ->assertCanSeeTableRecords([$regular, $emergency])
        ->assertSeeText('O+')
        ->assertSeeText('Pending Emergency')
        ->assertDontSeeText('Regular');
});

it('shows the patient on the list to the facility that owns the row', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    // Gated per row, not per column: Filament evaluates a column's visible()
    // once with no record, so gating the column itself hid the name from the
    // one facility entitled to it.
    Livewire::test(ListBloodRequests::class)
        ->assertCanSeeTableRecords([$request])
        ->assertSeeText('MARIA DELA CRUZ');
});

it('keeps the page title generic and shows the request on the page (R5.1)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    $page = Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()]);

    // The heading renders for every viewer who passes mayView(), peer facilities included, so it stays generic.
    expect($page->instance()->getRecordTitle())->toBe('Blood Request');

    $page->assertSeeText('MARIA DELA CRUZ')
        // R5.2: type and Rh are one atomic match criterion.
        ->assertSeeText('Pending O+ request')
        // R5.1: the slot picture behind the derived status.
        ->assertSeeText('2 of 2 still needed');
});

it('never exposes patient identity to another facility', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    app(PublishBloodRequestAction::class)->handle($request, $this->staff, $request->version);

    $peerBank = T::facility('Maasin Blood Bank');
    $peerUser = T::user(T::profile('Peer', 'Clerk'));
    $peerStaff = T::staff($peerUser, $peerBank, 'ADMINISTRATOR');

    Filament::setTenant($peerBank);
    $this->actingAs($peerUser, 'facility');

    // R7.4: the request itself and its per-component slot detail stay
    // readable network-wide once published...
    Livewire::test(ListNetworkBloodRequests::class)
        ->assertCanSeeTableRecords([$request]);

    // ...but patient identity is not part of that, under any tier.
    Livewire::test(ListNetworkBloodRequests::class)
        ->assertDontSeeText('Dela Cruz')
        ->assertDontSeeText('Maria');

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertDontSeeText('Dela Cruz')
        ->assertDontSeeText('Maria')
        // The whole section, not merely its contents: a labelled empty box
        // headed "Patient" still confirms a patient record exists here.
        ->assertDontSeeText('Patient');
});

/**
 * A request whose slots sit at the given statuses, with the real derivation left
 * to decide the request's own status. These are display assertions, so nothing
 * sets status directly.
 *
 * @param  array<string>  $slotStatuses
 */
function requestWithSlots(array $slotStatuses): BloodRequest
{
    $request = T::request(Filament::getTenant(), Filament::auth()->user()->bsfStaffAccount);

    foreach ($slotStatuses as $status) {
        T::requestUnit($request, 'WHOLE_BLOOD', $status);
    }

    app(BloodRequestStatusRecomputer::class)->recompute($request);

    return $request->refresh();
}

it('names every terminal state so a finished request never reads as still needed', function (): void {
    // The wording is keyed on the derived status, so each of these is driven
    // through the real derivation rather than by setting status directly.
    expect(BloodRequestDisplay::slotProgress(requestWithSlots(['PENDING', 'PENDING'])))
        ->toBe('2 of 2 still needed')
        // One slot still open of one delivered is still PENDING (R5.1-EX4), so
        // this is the commonest live state and needs wording of its own.
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['ON_SITE', 'PENDING'])))
        ->toBe('1 of 2 still needed')
        // A unit still in a van is assigned, and isOnSiteOrLater() correctly
        // refuses to count it as arrived.
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['ON_SITE', 'IN_TRANSIT'])))
        ->toBe('1 of 2 on site')
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['ON_SITE', 'ON_SITE'])))
        ->toBe('2 of 2 on site')
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['ISSUED', 'ISSUED'])))
        ->toBe('2 slots issued')
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['CANCELLED', 'CANCELLED'])))
        ->toBe('2 slots cancelled')
        // One slot, so singular - "1 slots cancelled" is the kind of thing that
        // makes a technician stop trusting the rest of the wording.
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['CANCELLED'])))
        ->toBe('1 slot cancelled')
        // Nothing pending and nothing arrived: the unit is assigned and the request says how many are on site.
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['SCREENING_UNIT'])))
        ->toBe('0 of 1 on site')
        // A cancelled slot is no longer needed, so it is in none of the counts (R5.1): the figures speak of the
        // slots that remain.
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['SCREENING_UNIT', 'CANCELLED'])))
        ->toBe('0 of 1 on site')
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['PENDING', 'PENDING', 'CANCELLED'])))
        ->toBe('2 of 2 still needed')
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['ON_SITE', 'IN_TRANSIT', 'CANCELLED'])))
        ->toBe('1 of 2 on site')
        // Two issued and the rest cancelled is a cancelled request (R5.1), which speaks of its cancelled slots.
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['ISSUED', 'ISSUED', 'CANCELLED'])))
        ->toBe('1 of 3 cancelled')
        ->and(BloodRequestDisplay::slotProgress(requestWithSlots(['ISSUED', 'ON_SITE', 'CANCELLED'])))
        ->toBe('2 of 2 on site');
});

it('leaves a cancelled slot out of what the request\'s status adds up to (R5.1)', function (): void {
    // The others are on site, so the request has its units, whatever became of the slot that is no longer needed.
    expect(requestWithSlots(['ON_SITE', 'CANCELLED'])->status)->toBe(BloodRequestStatus::UnitsOnSite)
        ->and(requestWithSlots(['ON_SITE', 'IN_TRANSIT', 'CANCELLED'])->status)->toBe(BloodRequestStatus::UnitsAssigned)
        // A slot still waiting for a unit keeps it pending, cancelled slots or not.
        ->and(requestWithSlots(['ON_SITE', 'PENDING', 'CANCELLED'])->status)->toBe(BloodRequestStatus::Pending);
});

it('separates a request that still needs a unit from one whose slots all have a unit, and only the first can be published (R5.1)', function (): void {
    // Every slot has its unit, wherever it is: nothing more is needed, so it is neither Pending nor on site yet.
    expect(requestWithSlots(['SCREENING_UNIT'])->status)->toBe(BloodRequestStatus::UnitsAssigned)
        ->and(requestWithSlots(['READY_FOR_PICKUP', 'IN_TRANSIT'])->status)->toBe(BloodRequestStatus::UnitsAssigned)
        ->and(requestWithSlots(['ON_SITE', 'SCREENING_UNIT'])->status)->toBe(BloodRequestStatus::UnitsAssigned)
        // On site only once every unit has arrived.
        ->and(requestWithSlots(['ON_SITE', 'ISSUED'])->status)->toBe(BloodRequestStatus::UnitsOnSite)
        // A slot still waiting keeps it pending.
        ->and(requestWithSlots(['SCREENING_UNIT', 'PENDING'])->status)->toBe(BloodRequestStatus::Pending);

    $assigned = requestWithSlots(['SCREENING_UNIT']);

    expect(fn() => app(PublishBloodRequestAction::class)->handle($assigned, $this->staff))
        ->toThrow(ValidationException::class);
});

it('cancels a request whose remaining slots were cancelled but which already issued a unit', function (): void {
    // R5.1: "all remaining (not-yet-issued) slots are cancelled; already-issued
    // slots are unaffected." So [ISSUED, CANCELLED] IS the cancelled state -
    // decisions.md puts it the other way round, "already-issued slots survive a
    // cancellation", which only means something if that combination exists.
    //
    // It used to derive PENDING: no slot was open for match, the set was not all
    // ISSUED, and not every slot was CANCELLED, so it fell through to the
    // fallback. The consequence was not cosmetic - PENDING is the only status
    // PublishBloodRequestAction accepts, and it is the state that keeps a
    // request attractive to donors, so a request that had already given a unit
    // out and cancelled everything after it stayed publishable.
    $request = requestWithSlots(['ISSUED', 'CANCELLED']);

    expect($request->status)->toBe(BloodRequestStatus::Cancelled)
        // The whole count is the cancelled count only while nothing went out;
        // "2 slots cancelled" here would report an issued unit as cancelled.
        ->and(BloodRequestDisplay::slotProgress($request))->toBe('1 of 2 cancelled');

    expect(fn() => app(PublishBloodRequestAction::class)->handle($request, $this->staff))
        ->toThrow(ValidationException::class);

    expect($request->refresh()->published_at)->toBeNull();
});

it('still cancels a request where every slot was cancelled, issued or not', function (): void {
    // The pre-existing reading, kept so the fix above cannot be read as
    // narrowing it.
    expect(requestWithSlots(['CANCELLED', 'CANCELLED'])->status)
        ->toBe(BloodRequestStatus::Cancelled);

    expect(requestWithSlots(['CANCELLED'])->status)
        ->toBe(BloodRequestStatus::Cancelled);
});

it('names an unverified facility\'s done request as transferred, not issued', function (): void {
    // R5.2: such a request is resolved by handing the unit off the system, never
    // by issuing it, so "issued" would name an event that never happened.
    $request = T::request(
        $this->bank,
        $this->staff,
        forUnverifiedFacility: T::unverifiedFacility('Rural Outreach Station'),
    );

    T::requestUnit($request, 'WHOLE_BLOOD', 'TRANSFERRED_OUT_OF_SYS');
    app(BloodRequestStatusRecomputer::class)->recompute($request);

    expect($request->refresh()->status)->toBe(BloodRequestStatus::Done)
        ->and(BloodRequestDisplay::slotProgress($request->refresh()))->toBe('1 slot transferred');
});

it('drops the publish action once the request is published', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    // R5.1: publishing is one-way and only ever permitted while PENDING, so
    // once it is done the button is gone rather than offering a refusal, and
    // the Visibility badge in the summary is what says so instead.
    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('publish');

    app(PublishBloodRequestAction::class)->handle($request, $this->staff, $request->version);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionHidden('publish')
        ->assertSeeText('Published');
});

it('disables Publish, with a reason, on a request that is no longer pending (R5.1, B92)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    DB::table('blood_requests')->where('id', $request->getKey())->update(['status' => BloodRequestStatus::Cancelled->value]);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionDisabledWithReason('publish');

    expect(fn() => app(PublishBloodRequestAction::class)->handle($request->fresh(), $this->staff, $request->fresh()->version))
        ->toThrow(ValidationException::class);
});

it('summarizes a linked unit in the slot table for the facility holding it, and only that facility', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    $slot = $request->units()->first();

    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
    ]);

    // The custodian gets the whole summary and a link into the unit's record.
    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class])
        ->assertSeeText($unit->getKey())
        ->assertSeeText('O+ Whole blood')
        ->assertSeeText($slot->status->getLabel())
        ->assertSeeText('expires ' . $unit->expiration->format('M j, Y'));

    // A peer facility reads the published request but holds nothing, so
    // R7.4-AC/TAC leaves it the slot's own status and nothing about the unit.
    app(PublishBloodRequestAction::class)->handle($request, $this->staff, $request->version);

    $peerBank = T::facility('Maasin Blood Bank');
    $peerUser = T::user(T::profile('Peer', 'Clerk'));
    T::staff($peerUser, $peerBank, 'ADMINISTRATOR');

    Filament::setTenant($peerBank);
    $this->actingAs($peerUser, 'facility');

    Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class])
        ->assertSeeText($slot->status->getLabel())
        ->assertDontSeeText('expires');
});

it('eager loads linked units for the slot table', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    $slots = $request->units()->get();
    $units = collect();

    foreach ($slots as $slot) {
        $units->push(T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
            'request_id' => $request->getKey(),
            'request_unit_id' => $slot->getKey(),
        ]));
    }

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $page = Livewire::test(UnitsRelationManager::class, ['ownerRecord' => $request, 'pageClass' => ViewBloodRequest::class]);
        $queries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
    }

    // The slots' linked units are read in one query for all of them (the header buttons read the request's units on their own).
    $linkedUnitQueries = collect($queries)
        ->filter(fn(array $query): bool => str_contains(strtolower($query['query']), 'blood_units')
            && preg_match('/request_unit_id`?\s+in\s*\(/i', $query['query']) === 1);

    foreach ($units as $unit) {
        $page->assertSeeText($unit->getKey());
    }

    expect($linkedUnitQueries)->toHaveCount(1);
});

it('edits the emergency flag from the edit form and says it was done (R5.1)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    editRequestPage($request)
        ->fillForm(['is_emergency' => true])
        ->call('submit')
        ->assertNotified('Request updated');

    expect($request->refresh()->is_emergency)->toBeTrue();
});

it('shows the request as it now is after an action on its page (R5.1)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    $page = Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->callAction('publish');

    // The page's own copy moved with the action, and Publish, which only a private request offers, is gone.
    expect($page->instance()->getRecord()->published_at)->not->toBeNull();

    $page->assertActionHidden('publish');
});

it('shows the donations ongoing toward the request on its page, as the public card counts them (R7.4)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    foreach ([DonationAttemptStatus::WaitingInterview, DonationAttemptStatus::WaitingPhlebotomy, DonationAttemptStatus::Donated] as $status) {
        DonationAttempt::factory()->create([
            'request_id' => $request->getKey(),
            'status' => $status->value,
            'ended_at' => $status->isOpen() ? null : now(),
        ]);
    }

    // Two are still open; the one that ended is not counted.
    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertSchemaStateSet(['donations_ongoing' => 2]);
});

it('shows the donations ongoing on both lists (R7.4)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    app(PublishBloodRequestAction::class)->handle($request, $this->staff, $request->version);

    foreach ([DonationAttemptStatus::WaitingInterview, DonationAttemptStatus::WaitingCheckup, DonationAttemptStatus::Deferred] as $status) {
        DonationAttempt::factory()->create([
            'request_id' => $request->getKey(),
            'status' => $status->value,
            'ended_at' => $status->isOpen() ? null : now(),
        ]);
    }

    Livewire::test(ListBloodRequests::class)
        ->assertTableColumnStateSet('ongoing_attempts_count', 2, $request);

    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');
    $this->actingAs($outsider->user, 'facility');
    Filament::setTenant($otherBank);

    Livewire::test(ListNetworkBloodRequests::class)
        ->assertTableColumnStateSet('ongoing_attempts_count', 2, $request);
});

it('offers Our Units on the Stored tab, narrowed to the type, the components still waiting and available stock (R4.2)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm([
        'slots' => [
            ['component' => 'WHOLE_BLOOD', 'quantity' => 2],
            ['component' => 'PLATELETS', 'quantity' => 1],
            ['component' => 'PACKED_RBC', 'quantity' => 1],
        ],
    ]), $this->staff);

    // A slot that already has a unit no longer needs one, so its component is left out.
    $request->units()->where('component', 'PACKED_RBC')->update(['status' => RequestUnitStatus::ScreeningUnit->value]);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('matchingUnits')
        ->assertActionHasUrl('matchingUnits', BloodUnitResource::getUrl('index', [
            'tab' => 'stored',
            'filters' => [
                'blood_type' => ['value' => 'O|POSITIVE'],
                'component' => ['components' => ['WHOLE_BLOOD', 'PLATELETS']],
                'availability' => ['availability' => 'unreserved'],
            ],
        ]))
        ->assertActionShouldOpenUrlInNewTab('matchingUnits');

    // Another facility reading it once published can look at its own stock for it, too.
    app(PublishBloodRequestAction::class)->handle($request, $this->staff, $request->version);
    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');
    $this->actingAs($outsider->user, 'facility');
    Filament::setTenant($otherBank);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('matchingUnits');

    // Once no slot waits for a unit there is nothing to look for.
    $request->units()->update(['status' => RequestUnitStatus::ScreeningUnit->value]);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionDisabledWithReason('matchingUnits');
});

it('offers Network Stock with the request\'s type and the components still waiting, on our own request only (R7.4)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm([
        'slots' => [
            ['component' => 'WHOLE_BLOOD', 'quantity' => 2],
            ['component' => 'PLATELETS', 'quantity' => 1],
            ['component' => 'PACKED_RBC', 'quantity' => 1],
        ],
    ]), $this->staff);

    // A slot that already has a unit no longer needs one, so its component is not highlighted.
    $request->units()->where('component', 'PACKED_RBC')->update(['status' => RequestUnitStatus::ScreeningUnit->value]);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('matchingNetworkStock')
        ->assertActionHasUrl('matchingNetworkStock', NetworkStock::getUrl([
            'type' => 'O|POSITIVE',
            'components' => ['WHOLE_BLOOD', 'PLATELETS'],
        ]))
        ->assertActionShouldOpenUrlInNewTab('matchingNetworkStock');

    // Another facility reading it once published is not the one seeking stock for it.
    app(PublishBloodRequestAction::class)->handle($request, $this->staff, $request->version);
    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');
    $this->actingAs($outsider->user, 'facility');
    Filament::setTenant($otherBank);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionHidden('matchingNetworkStock');

    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);

    // Once no slot waits for a unit there is nothing to look for.
    $request->units()->update(['status' => RequestUnitStatus::ScreeningUnit->value]);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionDisabledWithReason('matchingNetworkStock');
});

it('offers the donor directory, narrowed to the request\'s blood type and available donors, on a pending request of ours or a published one in Network Requests, to blood banks only (R4.4)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('matchingDonors')
        ->assertActionHasUrl('matchingDonors', DonorResource::getUrl('index', ['filters' => [
            'blood_group' => ['value' => 'O+'],
            'currently_available' => ['isActive' => true],
        ]]))
        ->assertActionShouldOpenUrlInNewTab('matchingDonors');

    // Another blood bank asked to help, reading it once published, looks in its own directory for the same type.
    app(PublishBloodRequestAction::class)->handle($request, $this->staff, $request->version);
    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');
    $this->actingAs($outsider->user, 'facility');
    Filament::setTenant($otherBank);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('matchingDonors')
        ->assertActionHasUrl('matchingDonors', DonorResource::getUrl('index', ['filters' => [
            'blood_group' => ['value' => 'O+'],
            'currently_available' => ['isActive' => true],
        ]]))
        ->assertActionShouldOpenUrlInNewTab('matchingDonors');

    // A blood station has no donor directory (R4.4), so it has nothing to open.
    $station = T::facility('Other Station', BsfKind::BloodStation);
    $stationStaff = T::staff(T::user(T::profile()), $station, 'ADMINISTRATOR');
    $this->actingAs($stationStaff->user, 'facility');
    Filament::setTenant($station);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionHidden('matchingDonors');

    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);

    DB::table('blood_requests')->where('id', $request->getKey())->update(['status' => BloodRequestStatus::Cancelled->value]);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionDisabledWithReason('matchingDonors');
});

/*
| R2.7 — correcting the patient identity.
|
| The one field group on a request that staff may change in place: patients have
| no account and no blocking mechanism, so RA 10173 Sec. 16(d) correction is
| necessarily staff-mediated (decisions.md, R2.7). Patients are not blocked by
| anything, and correction is not time-limited, so neither status nor
| publication gates it.
*/

it('corrects the patient details and records who changed them', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    $version = $request->version;

    $corrected = app(EditBloodRequestAction::class)->handle($request, $this->staff, [
        'patient' => ppat('Maria Elena Reyes Dela-Cruz'),
    ], $version);

    expect($corrected->patient_name)->toBe('MARIA ELENA REYES DELA-CRUZ')
        ->and($corrected->patient_id)->not->toBeNull()
        ->and($corrected->updated_by)->toBe($this->staff->getKey())
        ->and($corrected->version)->toBe($version + 1);
});

it('leaves the lifecycle fields alone when correcting the patient', function (): void {
    // The status is derived from the slots and publishing is its own one-way action, so an edit must not be able to reach them.
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    $before = $request->only(['status', 'published_at', 'from_verified_bsf_id', 'requested_by']);

    app(EditBloodRequestAction::class)->handle($request, $this->staff, [
        'patient' => ppat('Maria Santos'),
        'status' => 'CANCELLED',
        'published_at' => now(),
        'from_verified_bsf_id' => 999,
    ], $request->version);

    expect($request->refresh()->only(array_keys($before)))->toBe($before);
});

it('names the patient chosen from the facility list, as the list holds the name, and refuses nobody chosen, a blocked patient or another facility\'s (R5.1, R5.6)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    $other = T::facility('Ormoc Blood Center');
    $otherStaff = T::staff(T::user(T::profile('Other', 'Clerk')), $other, 'ADMINISTRATOR');
    $theirs = app(PatientDirectory::class)->fromLine($other->getKey(), 'Their Patient', $otherStaff);
    $blocked = app(PatientDirectory::class)->fromLine($this->bank->getKey(), 'Blocked Patient', $this->staff);
    $blocked->update(['blocked_at' => now()]);

    $corrected = app(EditBloodRequestAction::class)->handle($request, $this->staff, ['patient' => ppat('  maria   reyes  santos ')], $request->version);

    expect($corrected->patient_name)->toBe('MARIA REYES SANTOS');

    foreach (['', '   ', (string) $theirs->getKey(), (string) $blocked->getKey()] as $choice) {
        expect(fn() => app(EditBloodRequestAction::class)->handle($corrected, $this->staff, ['patient' => $choice], $corrected->version))
            ->toThrow(ValidationException::class);
    }
});

it('refuses a correction from another facility', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    $peerBank = T::facility('Ormoc Blood Center');
    $peerStaff = T::staff(T::user(T::profile('Other', 'Clerk')), $peerBank, 'ADMINISTRATOR');

    expect(fn() => app(EditBloodRequestAction::class)->handle(
        $request,
        $peerStaff,
        ['patient' => ppat('Hijacked')],
        $request->version,
    ))->toThrow(AuthorizationException::class);

    expect($request->refresh()->patient_name)->toBe('MARIA DELA CRUZ');
});

it('refuses a correction written against a stale revision', function (): void {
    // The other half of the OCC contract: two staff cannot overwrite each other.
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    expect(fn() => app(EditBloodRequestAction::class)->handle(
        $request,
        $this->staff,
        ['patient' => ppat('Too Late')],
        $request->version + 5,
    ))->toThrow(ValidationException::class);

    expect($request->refresh()->patient_name)->toBe('MARIA DELA CRUZ');
});

it('corrects the patient details from the edit form', function (): void {
    // The wiring: the form is offered from the request's page, and saving writes through the action rather than straight to the model.
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])->assertActionVisible('editRequest');

    editRequestPage($request)
        ->fillForm(['patient' => ppat('Corrected Patient'), 'physician' => ppl('Dr. Lorna Reyes', physician: true)])
        ->call('submit')
        ->assertNotified('Request updated');

    expect($request->refresh()->patient_name)->toBe('CORRECTED PATIENT');
});

it('offers the public progress handoff immediately after publishing and on later visits', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm([
        'patient' => ppat('HANDOFFPRIVATESURNAMESENTINEL'),
    ]), $this->staff);
    $url = route('requests.progress', ['reference' => $request->getKey()]);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('share')
        ->mountAction('share')
        ->assertMountedActionModalDontSee($url)
        ->unmountAction()
        ->callAction('publish')
        ->assertHasNoActionErrors()
        ->mountAction('share')
        ->assertMountedActionModalSee(['Copy link', 'Copy reference', 'Anyone with the link'])
        ->assertSchemaStateSet(['public_progress_link' => $url]);

    expect($request->refresh()->published_at)->not->toBeNull();
    $notifications = Notification::query()->count();
    $attempts = DB::table('donation_attempts')->count();

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->mountAction('share')
        ->assertSchemaStateSet([
            'public_progress_link' => $url,
            'handoff_reference' => $request->getKey(),
        ]);

    auth('facility')->logout();
    $this->get($url)->assertOk()->assertInertia(fn(Assert $page) => $page
        ->component('request-progress')
        ->where('request', [
            'reference' => $request->getKey(),
            'status' => 'Pending',
            'donations_needed' => 2,
            'donations_ongoing' => 0,
            'donations_total' => 2,
            'units_ready' => 0,
        ]))
        ->assertDontSee('HANDOFFPRIVATESURNAMESENTINEL');

    expect($url)->not->toContain('HANDOFFPRIVATESURNAMESENTINEL');
    expect(Notification::query()->count())->toBe($notifications);
    expect(DB::table('donation_attempts')->count())->toBe($attempts);
});

it('does not offer handoff when publication is no longer permitted', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(), $this->staff);
    $page = Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->mountAction('publish');
    $request->update(['status' => BloodRequestStatus::Cancelled]);

    $page->callMountedAction()
        ->assertNotNotified()
        ->unmountAction();

    $page->mountAction('share')
        ->assertMountedActionModalDontSee(route('requests.progress', ['reference' => $request->getKey()]));

    expect($request->refresh()->published_at)->toBeNull();
});

it('keeps handoff controls off a peer facility request', function (): void {
    $peer = T::facility('Handoff Peer Bank');
    $staff = T::staff(T::user(T::profile()), $peer);
    $request = T::request($peer, $staff, published: true);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertSuccessful()
        ->mountAction('share')
        ->assertMountedActionModalDontSee(['Copy link', route('requests.progress', ['reference' => $request->getKey()])]);
});

it('keeps the handoff available after a published request closes', function (BloodRequestStatus $status): void {
    $request = T::request($this->bank, $this->staff, published: true);
    $request->update(['status' => $status]);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->mountAction('share')
        ->assertSchemaStateSet(['public_progress_link' => route('requests.progress', ['reference' => $request->getKey()])]);
})->with([BloodRequestStatus::Done, BloodRequestStatus::Cancelled]);

it('copies each handoff value with honest success and failure feedback', function (): void {
    $request = T::request($this->bank, $this->staff, published: true);
    $page = Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->mountAction('share')
        ->assertMountedActionModalSee('Anyone with the link can view aggregate progress without an account.');
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $page->getMountedActionModalHtml());
    $xpath = new DOMXPath($dom);
    $handlers = [];

    foreach (['Copy link', 'Copy reference'] as $label) {
        $buttons = $xpath->query('//button[@aria-label="' . $label . '" or contains(normalize-space(.), "' . $label . '")]');
        expect($buttons->length)->toBe(1);
        $handlers[] = $buttons->item(0)->getAttribute('x-on:click');
    }

    $process = new Process(['node', base_path('tests/js/request-handoff.helper.cjs')]);
    $process->setInput(json_encode([
        'handlers' => $handlers,
        'values' => [route('requests.progress', ['reference' => $request->getKey()]), $request->getKey()],
    ], JSON_THROW_ON_ERROR));
    $process->run();

    expect($process->getErrorOutput())->toBe('');
    expect($process->getExitCode())->toBe(0, $process->getOutput());
});

it('names the physician as a person chosen from the physicians on the facility list, the one person whoever chooses them (R5.1, R3.8)', function (): void {
    $choice = ppl('Dr. Ana Reyes', physician: true);

    $first = app(CreateBloodRequestAction::class)->handle(requestForm(['physician' => $choice]), $this->staff);
    $second = app(CreateBloodRequestAction::class)->handle(requestForm(['physician' => $choice]), $this->staff);

    $person = FacilityPersonnel::query()->forFacility($this->bank->getKey())->where('name', 'DR. ANA REYES')->sole();

    expect($first->physician)->toBe('DR. ANA REYES')
        ->and($first->physician_personnel_id)->toBe($person->id)
        ->and($second->physician_personnel_id)->toBe($person->id)
        ->and($person->isPhysician())->toBeTrue();
});

it('refuses a request with no physician, a blocked one, or one who is not on the physicians list (R5.1, R3.8)', function (): void {
    foreach (['', '   '] as $blank) {
        expect(fn() => app(CreateBloodRequestAction::class)->handle(requestForm(['physician' => $blank]), $this->staff))
            ->toThrow(ValidationException::class);
    }

    $blocked = FacilityPersonnel::factory()->physician()->blocked()->create([
        'bsf_verified_id' => $this->bank->getKey(),
        'created_by' => $this->staff->getKey(),
        'last_name' => 'Removed',
        'first_name' => 'Dr.',
    ]);
    $nurse = FacilityPersonnel::factory()->create(['bsf_verified_id' => $this->bank->getKey(), 'created_by' => $this->staff->getKey()]);

    foreach ([$blocked, $nurse] as $person) {
        expect(fn() => app(CreateBloodRequestAction::class)->handle(requestForm(['physician' => 'p:' . $person->getKey()]), $this->staff))
            ->toThrow(ValidationException::class);
    }

    expect(BloodRequest::query()->count())->toBe(0);
});

it('starts the physician empty on the form and will not record the request without one (R5.1)', function (): void {
    $form = [
        'patient' => ppat('Maria Dela Cruz'),
        'blood_type' => 'O|NEGATIVE',
        'lines' => 1,
        'component_1' => 'WHOLE_BLOOD',
        'quantity_1' => 1,
    ];

    Livewire::test(CreateBloodRequest::class)
        ->assertFormSet(fn(array $state): bool => blank($state['physician'] ?? null))
        ->fillForm($form)
        ->call('submit')
        ->assertHasFormErrors(['physician' => 'required']);

    expect(BloodRequest::query()->count())->toBe(0);
});

it('corrects the physician on the edit form, to a physician on the facility list (R5.1)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(['physician' => ppl('Dr. Ana Reyes', physician: true)]), $this->staff);
    $other = ppl('Dr. Ben Cruz', physician: true);

    editRequestPage($request)
        ->fillForm(['physician' => $other, 'patient' => ppat('Maria Dela Cruz')])
        ->call('submit')
        ->assertNotified('Request updated');

    $corrected = FacilityPersonnel::query()->forFacility($this->bank->getKey())->where('name', 'DR. BEN CRUZ')->sole();

    expect($request->refresh()->physician)->toBe('DR. BEN CRUZ')
        ->and($request->physician_personnel_id)->toBe($corrected->id);
});

it('shows the physician to the requesting facility only (R5.1, R7.4)', function (): void {
    $request = app(CreateBloodRequestAction::class)->handle(requestForm(['physician' => ppl('Dr. Visible Only', physician: true)]), $this->staff);
    app(PublishBloodRequestAction::class)->handle($request, $this->staff);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])->assertSee('DR. VISIBLE ONLY');

    $outsider = T::staff(T::user(T::profile('Outsider', 'Other')), T::facility('Maasin Blood Bank'), 'ADMINISTRATOR');
    $this->actingAs($outsider->user, 'facility');
    Filament::setTenant($outsider->bsfVerified);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])->assertDontSee('DR. VISIBLE ONLY');
});
