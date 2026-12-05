<?php

use App\Filament\Facility\Resources\BloodRequests\Pages\ListBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListNetworkBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ViewBloodRequest;
use App\Filament\Infolist\Components\RequestProgressionEntry;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R5.1 — the request lists are one list each in tabs. Our Requests has a tab for each status; Network Requests groups
 * them into needing units, units arranged and closed. Neither list shows more than before: a tab only narrows it.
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

/** A request in the given status, made by the given facility (published when asked). */
function requestIn(string $status, $facility, $staff, bool $published = false): string
{
    $request = T::request($facility, $staff, published: $published);
    $request->update(['status' => $status]);

    return $request->getKey();
}

/** The references listed in a tab. */
function requestsInTab(string $page, string $tab): array
{
    return Livewire::test($page)
        ->set('activeTab', $tab)
        ->instance()
        ->getTableRecords()
        ->pluck('id')
        ->all();
}

it('files each of the facility\'s requests under the tab for its status, and every one under All (R5.1)', function (): void {
    $by = fn (string $status) => requestIn($status, $this->bank, $this->staff);

    $pending = $by('PENDING');
    $assigned = $by('UNITS_ASSIGNED');
    $onSite = $by('UNITS_ON_SITE');
    $done = $by('DONE');
    $cancelled = $by('CANCELLED');

    expect(requestsInTab(ListBloodRequests::class, 'needs_units'))->toBe([$pending])
        ->and(requestsInTab(ListBloodRequests::class, 'units_assigned'))->toBe([$assigned])
        ->and(requestsInTab(ListBloodRequests::class, 'units_on_site'))->toBe([$onSite])
        ->and(requestsInTab(ListBloodRequests::class, 'done'))->toBe([$done])
        ->and(requestsInTab(ListBloodRequests::class, 'cancelled'))->toBe([$cancelled])
        ->and(requestsInTab(ListBloodRequests::class, 'all'))->toEqualCanonicalizing([$pending, $assigned, $onSite, $done, $cancelled]);
});

it('keeps an unverified facility\'s paper request off Our Requests, which it is reached from the donation or the unit for (R5.2)', function (): void {
    $ours = requestIn('PENDING', $this->bank, $this->staff);
    $paper = T::request($this->bank, $this->staff, forUnverifiedFacility: T::unverifiedFacility())->getKey();

    expect(requestsInTab(ListBloodRequests::class, 'all'))->toBe([$ours])
        ->and(requestsInTab(ListBloodRequests::class, 'needs_units'))->not->toContain($paper);
});

it('opens both request lists on Needs units (R5.1)', function (): void {
    Livewire::test(ListBloodRequests::class)->assertSet('activeTab', 'needs_units');
    Livewire::test(ListNetworkBloodRequests::class)->assertSet('activeTab', 'needs_units');
});

it('shows the request facts and makes its units and history accessible', function (): void {
    $request = T::request($this->bank, $this->staff, bloodType: 'AB', rhFactor: 'NEGATIVE');
    T::requestUnit($request, 'PLATELETS');

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertSeeText('AB-')
        ->assertSeeText('Ormoc Blood Bank')
        ->assertSeeText('Units requested')
        ->assertSeeText('Request history');
});

it('keeps the outside patient facility distinct from the facility managing a paper request', function (): void {
    $outside = T::unverifiedFacility('Outside Referral Station');
    $request = T::request($this->bank, $this->staff, forUnverifiedFacility: $outside);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertSeeText('Patient’s facility')
        ->assertSeeText('Outside Referral Station')
        ->assertSeeText('Managing facility')
        ->assertSeeText('Ormoc Blood Bank');
});

it('shows status and patient in the native header while hiding patient identity from another facility (R5.1)', function (): void {
    $request = T::request($this->bank, $this->staff, bloodType: 'AB', rhFactor: 'NEGATIVE', published: true);
    $request->update([
        'is_emergency' => true,
        'patient_name' => 'PrivateSentinelFirstname PrivateSentinelLastname',
    ]);
    T::requestUnit($request);
    T::requestUnit($request);
    T::requestUnit($request, status: 'ISSUED');

    $page = Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])->instance();

    expect($page->getHeading())->toContain('Pending', 'Emergency', 'AB-')
        ->and($page->getSubheading())->toBe('PrivateSentinelFirstname PrivateSentinelLastname');

    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');
    $this->actingAs($outsider->user, 'facility');
    Filament::setTenant($otherBank);

    $page = Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertDontSee('PrivateSentinelLastname')
        ->assertDontSee('PrivateSentinelFirstname')
        ->instance();

    expect($page->getHeading())->toContain('Pending', 'Emergency', 'AB-')
        ->and($page->getSubheading())->toBe('Ormoc Blood Bank');
});

it('keeps closed request headers free of emergency priority', function (string $status, string $slotStatus, string $heading): void {
    $request = T::request($this->bank, $this->staff);
    $request->update(['status' => $status, 'is_emergency' => true]);
    T::requestUnit($request, status: $slotStatus);

    $page = Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])->instance();

    expect($page->getHeading())->toContain($heading, 'O+')->not->toContain('Emergency')
        ->and($page->getSubheading())->toBe('Requested Patient');
})->with([
    'done' => ['DONE', 'ISSUED', 'Done'],
    'cancelled' => ['CANCELLED', 'CANCELLED', 'Cancelled'],
]);

it('offers publication, matching and editing on an open own request', function (): void {
    $request = T::request($this->bank, $this->staff);
    T::requestUnit($request);

    Livewire::test(ViewBloodRequest::class, ['record' => $request->getKey()])
        ->assertActionVisible('publish')
        ->assertActionVisible('matchingUnits')
        ->assertActionVisible('editRequest')
        ->assertActionVisible('share');
});

it('groups other facilities\' published requests by whether they need units, have them arranged, or are closed (R5.1)', function (): void {
    $other = T::facility('Other Blood Bank');
    $otherStaff = T::staff(T::user(T::profile('Other', 'Clerk')), $other, 'ADMINISTRATOR');
    $by = fn (string $status, bool $published = true) => requestIn($status, $other, $otherStaff, $published);

    $pending = $by('PENDING');
    $assigned = $by('UNITS_ASSIGNED');
    $onSite = $by('UNITS_ON_SITE');
    $done = $by('DONE');
    $cancelled = $by('CANCELLED');
    $private = $by('PENDING', published: false);

    // The facility's own request is on none of Network Requests' tabs.
    $mine = requestIn('PENDING', $this->bank, $this->staff, published: true);

    expect(requestsInTab(ListNetworkBloodRequests::class, 'needs_units'))->toBe([$pending])
        ->and(requestsInTab(ListNetworkBloodRequests::class, 'units_arranged'))->toEqualCanonicalizing([$assigned, $onSite])
        ->and(requestsInTab(ListNetworkBloodRequests::class, 'closed'))->toEqualCanonicalizing([$done, $cancelled])
        ->and(requestsInTab(ListNetworkBloodRequests::class, 'all'))->toEqualCanonicalizing([$pending, $assigned, $onSite, $done, $cancelled])
        ->and(requestsInTab(ListNetworkBloodRequests::class, 'all'))->not->toContain($private)->not->toContain($mine);
});

it('lists the requests being worked emergencies first then the longest waiting, and the rest newest first (R5.1)', function (): void {
    $made = function (string $status, bool $emergency, string $ago, $facility = null, $staff = null, bool $published = false): string {
        $request = T::request($facility ?? $this->bank, $staff ?? $this->staff, published: $published);
        $request->update(['status' => $status, 'is_emergency' => $emergency, 'requested_at' => now()->sub($ago)]);

        return $request->getKey();
    };

    $olderPlain = $made('PENDING', false, '3 days');
    $newerPlain = $made('PENDING', false, '1 day');
    $newerEmergency = $made('PENDING', true, '1 hour');
    $olderEmergency = $made('PENDING', true, '2 days');
    $oldDone = $made('DONE', false, '5 days');
    $newDone = $made('DONE', false, '2 hours');

    // Being worked: emergencies first, each group with the longest waiting first.
    expect(requestsInTab(ListBloodRequests::class, 'needs_units'))->toBe([$olderEmergency, $newerEmergency, $olderPlain, $newerPlain]);

    // Finished, and All: newest first, the emergency flag no longer ranking anything.
    expect(requestsInTab(ListBloodRequests::class, 'done'))->toBe([$newDone, $oldDone])
        ->and(requestsInTab(ListBloodRequests::class, 'all'))->toBe([$newerEmergency, $newDone, $newerPlain, $olderEmergency, $olderPlain, $oldDone]);

    // The network lists follow the same rule.
    $other = T::facility('Other Blood Bank');
    $otherStaff = T::staff(T::user(T::profile('Other', 'Clerk')), $other, 'ADMINISTRATOR');
    $plain = $made('PENDING', false, '4 days', $other, $otherStaff, true);
    $emergency = $made('PENDING', true, '1 hour', $other, $otherStaff, true);
    $closed = $made('CANCELLED', false, '9 days', $other, $otherStaff, true);
    $closedNew = $made('DONE', false, '1 day', $other, $otherStaff, true);

    expect(requestsInTab(ListNetworkBloodRequests::class, 'needs_units'))->toBe([$emergency, $plain])
        ->and(requestsInTab(ListNetworkBloodRequests::class, 'closed'))->toBe([$closedNew, $closed]);
});

it('draws the request\'s progression on its page for the facility that made it, and not on another facility\'s request (R5.1, R7.4)', function (): void {
    $other = T::facility('Other Blood Bank');
    $otherStaff = T::staff(T::user(T::profile('Other', 'Clerk')), $other, 'ADMINISTRATOR');

    $own = T::request($this->bank, $this->staff);
    T::requestUnit($own);
    $theirs = T::request($other, $otherStaff, published: true);
    T::requestUnit($theirs);

    $entryOn = fn (string $request) => collect(Livewire::test(ViewBloodRequest::class, ['record' => $request])->instance()->getSchema('infolist')->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof RequestProgressionEntry);

    expect($entryOn($own->getKey()))->not->toBeNull()
        ->and(collect($entryOn($own->getKey())->progression()->steps)->pluck('label')->all())->toBe(['Requested', 'Assign units', 'Units on site', 'Crossmatch units', 'Issue units'])
        ->and($entryOn($theirs->getKey()))->toBeNull();
});
