<?php

use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Pages\Dashboard;
use App\Filament\Facility\Resources\BloodDrives\Pages\ListBloodDrives;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListBloodRequests;
use App\Filament\Facility\Resources\BloodRequests\Pages\ListNetworkBloodRequests;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\Pages\ListBloodUnits;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ListDonationAttempts;
use App\Filament\Facility\Resources\InboundBatches\InboundBatchResource;
use App\Filament\Facility\Widgets\BloodDrivesWidget;
use App\Filament\Facility\Widgets\DonationsWidget;
use App\Filament\Facility\Widgets\NeedsAttentionWidget;
use App\Filament\Facility\Widgets\RecentEventLogTable;
use App\Filament\Facility\Widgets\RequestsWidget;
use App\Filament\Facility\Widgets\ShortagesTable;
use App\Filament\Facility\Widgets\StockWidget;
use App\Models\BloodDrive;
use App\Models\BloodDriveTimeline;
use App\Models\BloodUnitTimeline;
use App\Models\BsfScarcitySetting;
use App\Models\BsfScarcityThreshold;
use App\Models\DonationAttempt;
use App\Services\Reports\FacilityReports;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use LaBoiteACode\FilamentDashboardWidgets\Data\Detail;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| The facility's dashboard: each card counts what the list it opens shows, for this facility only, and a widget is shown
| only to someone who may open what it leads to (a blood station records no donations; only an administrator reads the
| event log).
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->adminUser = T::user(T::profile('Head', 'Bank'));
    $this->admin = T::staff($this->adminUser, $this->bank, 'ADMINISTRATOR');
    $this->clerkUser = T::user(T::profile('Clerk', 'Blood'));
    $this->clerk = T::staff($this->clerkUser, $this->bank, 'STAFF');
    $this->other = T::facility('Other Blood Bank');
    $this->otherStaff = T::staff(T::user(T::profile('Other', 'Clerk')), $this->other, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->adminUser, 'facility');
    Filament::setTenant($this->bank);
});

/** @return array<string, Stat|Detail> keyed by label */
function dashboardCards(string $widget): array
{
    $method = is_subclass_of($widget, StatsOverviewWidget::class) ? 'getStats' : 'getDetails';
    $stats = (new ReflectionMethod($widget, $method))->invoke(new $widget);

    return collect($stats)->keyBy(fn ($stat): string => $stat->getLabel())->all();
}

it('counts this facility\'s own units, requests and stock, and none of another facility\'s, by the lists\' own tabs', function (): void {
    T::unit($this->bank, $this->admin, BloodUnitStatus::ToDiscard);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    // Another facility's units are not counted.
    T::unit($this->other, $this->otherStaff, BloodUnitStatus::ToDiscard);
    T::unit($this->other, $this->otherStaff, BloodUnitStatus::Stored);

    $emergency = T::request($this->bank, $this->admin);
    $emergency->update(['is_emergency' => true]);
    T::requestUnit($emergency);
    T::requestUnit(T::request($this->bank, $this->admin));
    // A published request of another facility is on Network Requests, not ours; an emergency one is also a network emergency.
    T::requestUnit(T::request($this->other, $this->otherStaff, published: true));
    $networkEmergency = T::request($this->other, $this->otherStaff, published: true);
    $networkEmergency->update(['is_emergency' => true]);
    T::requestUnit($networkEmergency);
    // Not published, so not on the network at all.
    $private = T::request($this->other, $this->otherStaff);
    $private->update(['is_emergency' => true]);
    T::requestUnit($private);

    $attention = dashboardCards(NeedsAttentionWidget::class);
    $stock = dashboardCards(StockWidget::class);
    $requests = dashboardCards(RequestsWidget::class);

    expect($attention['Units To Discard']->getValue())->toBe(1)
        ->and($attention['Emergency Requests']->getValue())->toBe(1)
        ->and($attention['Emergency Requests']->getColor())->toBe('danger')
        // Nothing waiting is grey.
        ->and($attention['Inbound Batches']->getValue())->toBe(0)
        ->and($attention['Inbound Batches']->getColor())->toBe('gray')
        ->and($stock['Available']->getValue())->toBe(2)
        ->and($requests['Our requests needing units']->getValue())->toBe(2)
        ->and($requests['Network requests needing units']->getValue())->toBe(2)
        ->and($attention['Network Emergencies']->getValue())->toBe(1)
        ->and($attention['Network Emergencies']->getColor())->toBe('danger');
});

it('shows on each card the number its list shows when the card is opened', function (): void {
    T::unit($this->bank, $this->admin, BloodUnitStatus::ToDiscard);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['destination_bsf_id' => $this->other->bsf_id]);
    $emergency = T::request($this->bank, $this->admin);
    $emergency->update(['is_emergency' => true]);
    T::requestUnit($emergency);
    T::requestUnit(T::request($this->bank, $this->admin));
    $networkEmergency = T::request($this->other, $this->otherStaff, published: true);
    $networkEmergency->update(['is_emergency' => true]);
    T::requestUnit($networkEmergency);
    T::requestUnit(T::request($this->other, $this->otherStaff, published: true));

    $attention = dashboardCards(NeedsAttentionWidget::class);
    $stock = dashboardCards(StockWidget::class);

    Livewire::test(ListBloodUnits::class)->set('activeTab', 'to_discard')->assertCountTableRecords($attention['Units To Discard']->getValue());

    // The stock card opens the Stored tab with the stock count's own filter on.
    Livewire::withQueryParams(['filters' => ['availability' => ['availability' => 'unreserved']]])
        ->test(ListBloodUnits::class)->set('activeTab', 'stored')->assertCountTableRecords($stock['Available']->getValue());

    // The Reserved figure opens the All tab on Reserved.
    Livewire::withQueryParams(['filters' => ['availability' => ['availability' => 'reserved']]])
        ->test(ListBloodUnits::class)->set('activeTab', 'all')->assertCountTableRecords($stock['Reserved']->getValue());

    Livewire::withQueryParams(['filters' => ['is_emergency' => ['value' => '1']]])
        ->test(ListBloodRequests::class)->set('activeTab', 'needs_units')->assertCountTableRecords($attention['Emergency Requests']->getValue());

    Livewire::withQueryParams(['filters' => ['is_emergency' => ['value' => '1']]])
        ->test(ListNetworkBloodRequests::class)->set('activeTab', 'needs_units')->assertCountTableRecords($attention['Network Emergencies']->getValue());
});

it('counts the units that expire in the next 48 hours, as the All tab\'s Expiring soon filter lists them (R4.2.4, R4.2.8, R7.6, B98)', function (): void {
    $this->freezeTime();
    $unit = fn (string $when, BloodUnitStatus $status = BloodUnitStatus::Stored, array $more = [], $facility = null, $staff = null) => T::unit(
        $facility ?? $this->bank, $staff ?? $this->admin, $status, ['expiration' => now()->modify($when), ...$more],
    );
    $component = fn ($root, string $when) => T::unit(
        $this->bank, $this->admin, BloodUnitStatus::Quarantined,
        ['root_id' => $root->serial_number, 'parent_id' => $root->serial_number, 'expiration' => now()->modify($when)], 'FRESH_FROZEN_PLASMA',
    );
    $root = fn (string $when) => $unit($when, BloodUnitStatus::ProcessedToComponent);

    // Counted: stored, still being processed, set aside for another facility, and a component that lasts longer than its
    // donation's whole-blood unit, which expires within the window.
    $unit('+1 hour');
    $unit('+47 hours');
    $unit('+48 hours');
    $unit('+3 hours', BloodUnitStatus::Processing);
    $unit('+3 hours', more: ['destination_bsf_id' => $this->other->bsf_id]);
    $component($root('+20 hours'), '+300 days');
    // Not counted: outside the window, already past, closed, a component with both far off, another facility's.
    $unit('+49 hours');
    $unit('+48 hours +1 second');
    $unit('-1 minute');
    $unit('+3 hours', BloodUnitStatus::Issued);
    $unit('+3 hours', BloodUnitStatus::InTransit);
    $unit('+3 hours', BloodUnitStatus::ToDiscard);
    $unit('+3 hours', BloodUnitStatus::Discarded);
    $component($root('+30 days'), '+300 days');
    $unit('+3 hours', facility: $this->other, staff: $this->otherStaff);

    expect(dashboardCards(NeedsAttentionWidget::class)['Expiring Soon']->getValue())->toBe(6);

});

it('shows the donations to a blood bank and not to a blood station (R4.4), and the event log to an administrator only (R7.5)', function (): void {
    // A blood bank's administrator: donations and the event log.
    expect(DonationsWidget::canView())->toBeTrue()
        ->and(RecentEventLogTable::canView())->toBeTrue();

    // Plain staff of the bank: donations, not the event log.
    $this->actingAs($this->clerkUser, 'facility');
    expect(DonationsWidget::canView())->toBeTrue()
        ->and(RecentEventLogTable::canView())->toBeFalse();

    // A blood station records no donations.
    $station = T::facility('Outreach Blood Station', BsfKind::BloodStation);
    $stationUser = T::user(T::profile('Station', 'Admin'));
    T::staff($stationUser, $station, 'ADMINISTRATOR');
    $this->actingAs($stationUser, 'facility');
    Filament::setTenant($station);

    expect(DonationsWidget::canView())->toBeFalse()
        ->and(StockWidget::canView())->toBeTrue()
        ->and(NeedsAttentionWidget::canView())->toBeTrue();
});

it('opens for a bank administrator, plain staff and a station\'s staff', function (): void {
    Livewire::test(Dashboard::class)->assertSuccessful();

    $this->actingAs($this->clerkUser, 'facility');
    Livewire::test(Dashboard::class)->assertSuccessful();

    $station = T::facility('Outreach Blood Station', BsfKind::BloodStation);
    $stationUser = T::user(T::profile('Station', 'Staff'));
    T::staff($stationUser, $station, 'STAFF');
    $this->actingAs($stationUser, 'facility');
    Filament::setTenant($station);
    Livewire::test(Dashboard::class)->assertSuccessful()
        ->assertSee('Blood drives')->assertSee('Stock')
        ->assertDontSee('Donation attempts')->assertDontSee('Recent activity');
});

it('renders summaries immediately with visible thirty second polling and preserves zero rows', function (): void {
    $activity = Livewire::test(RecentEventLogTable::class);
    Livewire::test(Dashboard::class)
        ->assertSee('Facility overview')
        ->assertSee('Current queue and month-to-date outcomes.')
        ->assertSee('No internal shortages')
        ->assertSee('An administrator must answer; staff can view')
        ->assertSee('wire:poll.30s.visible', escape: false)
        ->assertSee('x-on:visibilitychange.document', escape: false)
        ->assertSee('x-show="dashboardVisible"', escape: false)
        ->assertDontSee('wire:poll.5s', escape: false);

    foreach ([StockWidget::class, RequestsWidget::class, DonationsWidget::class, BloodDrivesWidget::class] as $widget) {
        Livewire::test($widget)->assertSee('See more')->assertSee('0')
            ->assertSee('wire:poll.30s.visible', escape: false)
            ->assertDontSee('fi-color-primary', escape: false);
    }

    $this->actingAs($this->clerkUser, 'facility');
    Livewire::test(Dashboard::class)->assertSee('Donation attempts')->assertDontSee('Recent activity');
    $activity->call('$refresh')->assertForbidden();
});

it('links reserved stock to exactly the stored unexpired units held here in either reservation direction', function (): void {
    $this->freezeTime();
    $slot = T::requestUnit(T::request($this->bank, $this->admin));
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['request_unit_id' => $slot->id]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['destination_bsf_id' => $this->other->bsf_id]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::InTransit, ['destination_bsf_id' => $this->other->bsf_id]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['destination_bsf_id' => $this->other->bsf_id, 'expiration' => now()->subSecond()]);
    T::unit($this->other, $this->otherStaff, BloodUnitStatus::Stored, ['destination_bsf_id' => $this->bank->bsf_id]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['expiration' => now()]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Processing);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Quarantined);

    $stock = dashboardCards(StockWidget::class);
    expect($stock['Reserved']->getValue())->toBe(2);
    expect($stock['Available']->getValue())->toBe(1);
    expect($stock['Quarantined and processing']->getValue())->toBe(2);

    parse_str(parse_url($stock['Reserved']->getUrl(), PHP_URL_QUERY), $parameters);
    Livewire::withQueryParams($parameters)->test(ListBloodUnits::class)->assertCountTableRecords(2);
    parse_str(parse_url($stock['Available']->getUrl(), PHP_URL_QUERY), $parameters);
    Livewire::withQueryParams($parameters)->test(ListBloodUnits::class)->assertCountTableRecords(1);
    Livewire::withQueryParams([])->test(ListBloodUnits::class)->set('activeTab', 'quarantined_processing')->assertCountTableRecords(2);
    expect(collect(app(FacilityReports::class)->stock($this->bank)['summary'])->firstWhere('label', 'Reserved')['count'])->toBe(2);
});

it('links each monthly outcome to exactly the same ended time range in Manila including both cancellations', function (): void {
    $this->travelTo(now('Asia/Manila')->setDate(2026, 11, 1)->setTime(0, 15));
    $donor = T::donor(T::profile('MonthlyPrivateSentinel'));
    $attempt = fn (DonationAttemptStatus $status, string $endedAt, bool $other = false) => DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $other ? $this->other->id : $this->bank->id,
        'created_by' => $other ? $this->otherStaff->id : $this->admin->id,
        'updated_by' => $other ? $this->otherStaff->id : $this->admin->id,
        'status' => $status,
        'started_at' => '2026-10-31 23:00:00',
        'ended_at' => $endedAt,
    ]);
    $attempt(DonationAttemptStatus::Donated, '2026-11-01 00:00:00');
    $attempt(DonationAttemptStatus::Donated, '2026-10-31 23:59:59');
    $attempt(DonationAttemptStatus::Donated, '2026-11-01 00:15:01');
    $attempt(DonationAttemptStatus::Donated, '2026-11-01 00:01:00', other: true);
    $attempt(DonationAttemptStatus::Deferred, '2026-11-01 00:15:00');
    $attempt(DonationAttemptStatus::DonorCancelled, '2026-11-01 00:05:00');
    $attempt(DonationAttemptStatus::BloodBankCancelled, '2026-11-01 00:10:00');

    $details = dashboardCards(DonationsWidget::class);
    foreach (['Donated this month' => 1, 'Deferred this month' => 1, 'Cancelled this month' => 2] as $label => $count) {
        expect($details[$label]->getValue())->toBe($count);
        parse_str(parse_url($details[$label]->getUrl(), PHP_URL_QUERY), $parameters);
        Livewire::withQueryParams($parameters)->test(ListDonationAttempts::class)->assertCountTableRecords($count);
    }

    Livewire::withQueryParams(['tab' => 'donated'])->test(ListDonationAttempts::class)->assertCountTableRecords(3);
    Livewire::test(DonationsWidget::class)->assertDontSee('MonthlyPrivateSentinel');
});

it('separates confirmed drive participation from invitations without changing the unfiltered tabs', function (): void {
    $this->freezeTime();
    BloodDrive::factory()->hostedBy($this->bank)->create(['created_by' => $this->admin->id]);
    BloodDrive::factory()->hostedBy($this->bank)->ongoing()->create(['created_by' => $this->admin->id]);
    $accepted = BloodDrive::factory()->hostedBy($this->other)->create(['created_by' => $this->otherStaff->id]);
    $pending = BloodDrive::factory()->hostedBy($this->other)->create(['created_by' => $this->otherStaff->id]);
    foreach ([$accepted, $pending] as $drive) {
        $drive->partners()->create([
            'partner_bsf_id' => $this->bank->id,
            'invited_at' => now()->subHour(),
            'accepted_at' => $drive->is($accepted) ? now() : null,
        ]);
    }
    BloodDrive::factory()->hostedBy($this->other)->create(['created_by' => $this->otherStaff->id]);
    BloodDrive::factory()->hostedBy($this->bank)->create(['created_by' => $this->admin->id, 'cancelled_at' => now(), 'cancelled_by' => $this->admin->id]);

    $details = dashboardCards(BloodDrivesWidget::class);
    foreach (['Upcoming' => 2, 'Ongoing' => 1, 'Pending invitations' => 1] as $label => $count) {
        expect($details[$label]->getValue())->toBe($count);
        parse_str(parse_url($details[$label]->getUrl(), PHP_URL_QUERY), $parameters);
        Livewire::withQueryParams($parameters)->test(ListBloodDrives::class)->assertCountTableRecords($count);
    }
    Livewire::withQueryParams(['tab' => 'upcoming'])->test(ListBloodDrives::class)->assertCountTableRecords(3);
    expect(dashboardCards(NeedsAttentionWidget::class)['Drive Invitations']->getValue())->toBe(1);
});

it('shows internal shortages with public alerts off, exact types, threshold equality and zero stock first', function (): void {
    $this->freezeTime();
    BsfScarcitySetting::create(['bsf_verified_id' => $this->bank->id, 'is_quantity_public_view' => false, 'public_alerts_whole_blood' => false]);
    foreach (['A', 'B', 'AB', 'O'] as $type) {
        foreach (['POSITIVE', 'NEGATIVE'] as $rh) {
            BsfScarcityThreshold::create(['bsf_verified_id' => $this->bank->id, 'type' => $type, 'rh_factor' => $rh, 'component' => 'WHOLE_BLOOD', 'threshold' => 0]);
        }
    }
    BsfScarcityThreshold::create(['bsf_verified_id' => $this->other->id, 'type' => 'O', 'rh_factor' => 'POSITIVE', 'component' => 'FRESH_FROZEN_PLASMA', 'threshold' => 50]);
    BsfScarcityThreshold::where('bsf_verified_id', $this->bank->id)->where('type', 'A')->where('rh_factor', 'POSITIVE')->update(['threshold' => 1]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['type' => 'A']);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['type' => 'O', 'rh_factor' => 'NEGATIVE']);
    T::unit($this->other, $this->otherStaff, BloodUnitStatus::Stored, ['type' => 'B']);

    $widget = Livewire::test(ShortagesTable::class)->assertSee('7 affected categories');
    $rows = $widget->instance()->getTableRecords();
    expect($rows)->toHaveCount(5);
    expect($rows->pluck('available')->all())->toBe([0, 0, 0, 0, 0]);
    expect($rows->pluck('blood_type')->all())->not->toContain('O-');

    $widget->mountAction(TestAction::make('viewAllShortages')->table())
        ->assertActionMounted(TestAction::make('viewAllShortages')->table())
        ->assertSchemaComponentExists('shortages', schema: 'mountedActionSchema0', checkComponentUsing: fn (RepeatableEntry $entry): bool => count($entry->getState()) === 7);
    $modal = $widget->getMountedActionModalHtml();
    expect($modal)->toContain('A+', 'AB-', 'O+', 'fi-modal-has-sticky-header', 'fi-modal-has-sticky-footer');
    expect($widget->instance()->getTable()->getRecordUrl($rows->first()))->toBeNull();
});

it('shows the latest five visible events by occurrence with corrections and subject links, and no patient identity', function (): void {
    $this->freezeTime();
    $unit = T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    $latest = null;
    for ($minutes = 7; $minutes >= 1; $minutes--) {
        $latest = BloodUnitTimeline::create([
            'blood_id' => $unit->getKey(), 'action' => 'STORED',
            'recorded_by' => $this->admin->id, 'bsf_verified_id_at_time' => $this->bank->id,
            'description' => 'Visible event '.$minutes, 'occured_at' => now()->subMinutes($minutes),
            'voided_at' => $minutes === 1 ? now() : null,
        ]);
    }
    $request = T::request($this->bank, $this->admin);
    $request->update(['patient_name' => 'PatientPrivateSentinel']);
    $unit->update(['request_id' => $request->id]);
    BloodUnitTimeline::create([
        'blood_id' => $unit->getKey(), 'action' => 'STORED',
        'recorded_by' => $this->otherStaff->id, 'bsf_verified_id_at_time' => $this->other->id,
        'description' => 'OtherFacilityPrivateSentinel', 'occured_at' => now(),
    ]);

    $widget = Livewire::test(RecentEventLogTable::class)
        ->assertSee('Visible event 1')->assertSee('corrected')
        ->assertDontSee('Visible event 6')->assertDontSee('OtherFacilityPrivateSentinel')
        ->assertDontSee('PatientPrivateSentinel')->assertSee('See more');
    $rows = $widget->instance()->getTableRecords();
    expect($rows)->toHaveCount(5);
    expect($rows->first()->log_uid)->toBe('bu-'.$latest->id);
    expect($widget->instance()->getTable()->getRecordUrl($rows->first()))
        ->toBe(BloodUnitResource::getUrl('view', ['record' => $unit]));
});

it('shows only a partner’s own drive decisions in recent activity', function (): void {
    $this->freezeTime();
    $drive = BloodDrive::factory()->hostedBy($this->other)->create(['created_by' => $this->otherStaff->id]);
    $drive->partners()->create(['partner_bsf_id' => $this->bank->id, 'invited_at' => now()->subDay(), 'accepted_at' => now()->subHour()]);
    BloodDriveTimeline::create([
        'blood_drive_id' => $drive->id, 'action' => 'INVITED_BSF_ACCEPTED', 'description' => 'Own acceptance',
        'recorded_by' => $this->admin->id, 'partner_bsf_id' => $this->bank->id, 'created_at' => now()->subHour(),
    ]);
    BloodDriveTimeline::create([
        'blood_drive_id' => $drive->id, 'action' => 'CREATED', 'description' => 'HostPrivateSentinel',
        'recorded_by' => $this->otherStaff->id, 'created_at' => now(),
    ]);

    $widget = Livewire::test(RecentEventLogTable::class)->assertSee('Own acceptance')->assertDontSee('HostPrivateSentinel');
    $row = $widget->instance()->getTableRecords()->first();
    expect($widget->instance()->getTable()->getRecordUrl($row))->not->toBeNull();

    $drive->partners()->delete();
    $widget->call('$refresh')->assertSee('Own acceptance');
    $row = $widget->instance()->getTableRecords()->first();
    expect($widget->instance()->getTable()->getRecordUrl($row))->toBeNull();
});

it('refreshes current stock on read without writing an audit event', function (): void {
    $auditsBefore = DB::table('audits')->count();
    $widget = Livewire::test(StockWidget::class)->assertSee('Available: 0');
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);
    $widget->call('$refresh')->assertSee('Available: 1');
    Livewire::test(Dashboard::class)->assertSuccessful();
    expect(DB::table('audits')->count())->toBe($auditsBefore);
});

it('links inbound attention to Inbound batches and keeps the soonest expiry identity', function (): void {
    $this->freezeTime();
    T::setAside(T::unit($this->other, $this->otherStaff, BloodUnitStatus::Stored), $this->bank, $this->otherStaff);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored, ['expiration' => now()->addMinutes(30), 'type' => 'AB', 'rh_factor' => 'NEGATIVE'], 'PLATELETS');
    $attention = dashboardCards(NeedsAttentionWidget::class);
    expect($attention['Inbound Batches']->getValue())->toBe(1);
    expect($attention['Expiring Soon']->getValue())->toBe(1);
    expect($attention['Expiring Soon']->getDescription())->toContain('AB-', 'Platelets', '30');
    expect($attention['Inbound Batches']->getUrl())->toBe(InboundBatchResource::getUrl('index'));
});

it('counts request stages rather than units and excludes paper requests and private network identity', function (): void {
    $assigned = T::request($this->bank, $this->admin);
    $assigned->update(['status' => 'UNITS_ASSIGNED']);
    T::requestUnit($assigned);
    T::requestUnit($assigned);
    $onSite = T::request($this->bank, $this->admin);
    $onSite->update(['status' => 'UNITS_ON_SITE']);
    T::requestUnit($onSite);
    $paper = T::request($this->bank, $this->admin, forUnverifiedFacility: T::unverifiedFacility('Dashboard Paper Station'));
    $paper->update(['is_emergency' => true]);
    T::requestUnit($paper);
    $network = T::request($this->other, $this->otherStaff, published: true);
    $network->update(['patient_name' => 'NetworkPatientPrivateSentinel']);
    T::requestUnit($network);

    $details = dashboardCards(RequestsWidget::class);
    expect($details['Our requests needing units']->getValue())->toBe(0);
    expect(dashboardCards(NeedsAttentionWidget::class)['Emergency Requests']->getValue())->toBe(0);
    foreach (['Our requests with units assigned', 'Our requests with units on site'] as $label) {
        expect($details[$label]->getValue())->toBe(1);
        parse_str(parse_url($details[$label]->getUrl(), PHP_URL_QUERY), $parameters);
        Livewire::withQueryParams($parameters)->test(ListBloodRequests::class)->assertCountTableRecords(1);
    }
    Livewire::test(RequestsWidget::class)->assertDontSee('NetworkPatientPrivateSentinel');
});

it('shows an explicit empty state when configured categories have stock above their thresholds', function (): void {
    $this->freezeTime();
    BsfScarcityThreshold::create(['bsf_verified_id' => $this->bank->id, 'type' => 'O', 'rh_factor' => 'POSITIVE', 'component' => 'WHOLE_BLOOD', 'threshold' => 0]);
    T::unit($this->bank, $this->admin, BloodUnitStatus::Stored);

    Livewire::test(ShortagesTable::class)->assertSee('0 affected categories')->assertSee('No internal shortages');
});
