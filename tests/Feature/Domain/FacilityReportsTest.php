<?php

use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DonationAttemptStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitTabs;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Services\Reports\FacilityReports;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.8, R7.4, R7.5 - the facility's reports: counts of its own records, events by the time the entry records, a voided
| entry never an event, a discard Expired or Staff and never by a failed test, and stock read through the same scopes the
| Our Units tabs use.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->other = T::facility('Maasin Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Head', 'Bank')), $this->bank, 'ADMINISTRATOR');
    $this->otherStaff = T::staff(T::user(T::profile('Other', 'Head')), $this->other, 'ADMINISTRATOR');
    $this->reports = app(FacilityReports::class);
    $this->from = Carbon::parse('2026-10-01');
    $this->to = Carbon::parse('2026-10-31');
});

/** One entry on a unit's log at a facility, as a count of an event. */
function reportEntry(BloodUnit $unit, $facility, BloodUnitAction $action, string $when, array $overrides = []): void
{
    DB::table('blood_unit_timeline')->insert(array_merge([
        'blood_id' => $unit->serial_number,
        'action' => $action->value,
        'recorded_by' => BsfStaffAccount::query()->where('bsf_verified_id', $facility->getKey())->value('id'),
        'bsf_verified_id_at_time' => $facility->getKey(),
        'description' => $action->getLabel(),
        'occured_at' => $when,
        'created_at' => $when,
    ], $overrides));
}

function reportCount(array $report, string $label): int
{
    return collect($report['summary'])->firstWhere('label', $label)['count'];
}

it('counts an event by when its entry records it, for the facility\'s own custody, and skips a voided entry (R7.8, R7.5)', function (): void {
    $inRange = T::unit($this->bank, $this->staff, BloodUnitStatus::Issued);
    $backdated = T::unit($this->bank, $this->staff, BloodUnitStatus::Issued);
    $before = T::unit($this->bank, $this->staff, BloodUnitStatus::Issued);
    $voided = T::unit($this->bank, $this->staff, BloodUnitStatus::Issued);
    $theirs = T::unit($this->other, $this->otherStaff, BloodUnitStatus::Issued);

    reportEntry($inRange, $this->bank, BloodUnitAction::Issued, '2026-10-15 09:00:00');
    // Typed late but recorded as having happened in the range.
    reportEntry($backdated, $this->bank, BloodUnitAction::Issued, '2026-10-02 09:00:00', ['created_at' => '2026-11-20 09:00:00']);
    reportEntry($before, $this->bank, BloodUnitAction::Issued, '2026-09-30 23:59:00');
    reportEntry($voided, $this->bank, BloodUnitAction::Issued, '2026-10-10 09:00:00', ['voided_at' => '2026-10-11 09:00:00']);
    reportEntry($theirs, $this->other, BloodUnitAction::Issued, '2026-10-15 09:00:00');

    $report = $this->reports->movement($this->bank, $this->from, $this->to);

    expect(reportCount($report, 'Issued'))->toBe(2)
        ->and($report['matrices'][0]['matrix']['rows']['O|POSITIVE']['cells']['WHOLE_BLOOD'])->toBe(2);
});

it('counts a unit received after another facility handed it over, and no other arrival (R7.8)', function (): void {
    $fromPeer = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $ownReturn = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $plainStore = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    reportEntry($fromPeer, $this->other, BloodUnitAction::Transferred, '2026-10-05 08:00:00');
    reportEntry($fromPeer, $this->bank, BloodUnitAction::Stored, '2026-10-06 08:00:00');
    reportEntry($ownReturn, $this->bank, BloodUnitAction::Transferred, '2026-10-05 08:00:00');
    reportEntry($ownReturn, $this->bank, BloodUnitAction::Stored, '2026-10-06 08:00:00');
    reportEntry($plainStore, $this->bank, BloodUnitAction::Stored, '2026-10-06 08:00:00');

    $report = $this->reports->movement($this->bank, $this->from, $this->to);

    expect(reportCount($report, 'Received from another facility'))->toBe(1)
        ->and(reportCount($report, 'Transferred out'))->toBe(1);
});

it('splits discards into Expired and Staff, a failed screening under Staff and named nowhere (R7.8, R7.7)', function (): void {
    $expired = T::unit($this->bank, $this->staff, BloodUnitStatus::Discarded);
    $failed = T::unit($this->bank, $this->staff, BloodUnitStatus::Discarded);
    $broken = T::unit($this->bank, $this->staff, BloodUnitStatus::Discarded);

    reportEntry($expired, $this->bank, BloodUnitAction::Expired, '2026-10-03 08:00:00');
    reportEntry($expired, $this->bank, BloodUnitAction::Discarded, '2026-10-04 08:00:00');
    reportEntry($failed, $this->bank, BloodUnitAction::FailedScreening, '2026-10-05 08:00:00');
    reportEntry($failed, $this->bank, BloodUnitAction::Discarded, '2026-10-06 08:00:00');
    reportEntry($broken, $this->bank, BloodUnitAction::Discarded, '2026-10-07 08:00:00');

    $report = $this->reports->discards($this->bank, $this->from, $this->to);

    expect(reportCount($report, 'Expired'))->toBe(1)
        ->and(reportCount($report, 'Discarded by staff'))->toBe(2)
        ->and(json_encode($report))->not->toContain('screening')->not->toContain('FAILED');
});

it('reads stock through the Our Units scopes, and counts only the facility\'s own units (R7.8, R7.6)', function (): void {
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['expiration' => now()->addDays(3)]);
    T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined);
    T::unit($this->bank, $this->staff, BloodUnitStatus::ToDiscard);
    // Past its expiration, not yet moved by the timer: held for discard all the same.
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['expiration' => now()->subHour()]);
    T::unit($this->bank, $this->staff, BloodUnitStatus::Issued);
    T::unit($this->other, $this->otherStaff, BloodUnitStatus::Stored);

    $report = $this->reports->stock($this->bank);

    expect(reportCount($report, 'Units held'))->toBe(5)
        ->and(reportCount($report, 'Available'))->toBe(2)
        ->and(reportCount($report, 'Available, expiring within 7 days'))->toBe(1)
        ->and(reportCount($report, 'Quarantined and processing'))->toBe(1)
        ->and(reportCount($report, 'Awaiting discard'))->toBe(2)
        ->and(reportCount($report, 'Awaiting discard'))->toBe(BloodUnitTabs::toDiscard(BloodUnit::query()->withoutGlobalScopes(), $this->bank->getKey())->count())
        ->and($report['matrices'][0]['matrix']['total'])->toBe(5);
});

it('counts donations by where they were recorded and when they ended, never by reason (R7.8)', function (): void {
    $donor = fn () => T::donor(T::profile('Donor'))->id;
    $drive = DB::table('blood_drives')->insertGetId([
        'venue_name' => 'City Hall', 'venue_latitude' => 11.0042, 'venue_longitude' => 124.6113,
        'complete_address' => 'City Hall, Ormoc City', 'start' => now()->addMonth(), 'end' => now()->addMonth()->addDay(),
        'headed_by_verified_bsf' => $this->bank->getKey(), 'created_by' => $this->staff->getKey(),
    ]);

    $attempt = fn (array $row) => DB::table('donation_attempts')->insert(array_merge([
        'donor_id' => $donor(),
        'blood_bank_id' => $this->bank->getKey(),
        'status' => DonationAttemptStatus::Donated->value,
        'started_at' => '2026-10-10 08:00:00',
        'ended_at' => '2026-10-10 09:00:00',
        'created_by' => $this->staff->getKey(),
        'updated_by' => $this->staff->getKey(),
        'version' => 1,
    ], $row));

    $attempt([]);
    $attempt([]);
    $attempt(['from_blood_drive_id' => $drive]);
    $attempt(['status' => DonationAttemptStatus::Deferred->value]);
    $attempt(['status' => DonationAttemptStatus::DonorCancelled->value]);
    $attempt(['started_at' => '2026-08-01 08:00:00', 'ended_at' => '2026-08-01 09:00:00']);

    $report = $this->reports->collections($this->bank, $this->from, $this->to);
    $places = collect($report['places'])->keyBy('place');

    expect($places['At the blood bank'])->toMatchArray(['started' => 4, 'donated' => 2, 'deferred' => 1, 'cancelled' => 1])
        ->and($places['At a blood drive'])->toMatchArray(['started' => 1, 'donated' => 1, 'deferred' => 0, 'cancelled' => 0]);
});

it('counts requests made, filled, cancelled and still open, with the median time to fill (R7.8)', function (): void {
    $made = fn (string $at, BloodRequestStatus $status, bool $emergency = false, $facility = null, $staff = null) => tap(
        T::request($facility ?? $this->bank, $staff ?? $this->staff),
        fn ($request) => $request->update(['requested_at' => $at, 'status' => $status->value, 'is_emergency' => $emergency]),
    );

    $slotEntry = fn ($request, RequestUnitAction $action, string $at) => T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::Pending->value)
        ->timeline()->create(['action' => $action, 'recorded_by' => $this->staff->getKey(), 'description' => $action->getLabel(), 'occured_at' => $at]);

    $fast = $made('2026-10-10 08:00:00', BloodRequestStatus::Done);
    $slotEntry($fast, RequestUnitAction::Issued, '2026-10-10 10:00:00');
    $slow = $made('2026-10-12 08:00:00', BloodRequestStatus::Done);
    $slotEntry($slow, RequestUnitAction::Issued, '2026-10-12 14:00:00');
    $cancelled = $made('2026-10-14 08:00:00', BloodRequestStatus::Cancelled);
    $slotEntry($cancelled, RequestUnitAction::RequesterCancelled, '2026-10-14 09:00:00');
    $made('2026-10-20 08:00:00', BloodRequestStatus::Pending, emergency: true);
    $made('2026-08-20 08:00:00', BloodRequestStatus::Pending);
    $made('2026-10-20 08:00:00', BloodRequestStatus::Pending, false, $this->other, $this->otherStaff);

    $report = $this->reports->requests($this->bank, $this->from, $this->to);

    expect(reportCount($report, 'Requests made'))->toBe(4)
        ->and(reportCount($report, 'Emergencies among those made'))->toBe(1)
        ->and(reportCount($report, 'Filled'))->toBe(2)
        ->and(reportCount($report, 'Cancelled'))->toBe(1)
        ->and(reportCount($report, 'Made and still open'))->toBe(1)
        // 2 hours and 6 hours: the median is the middle of the two.
        ->and($report['median_minutes'])->toBe(240);
});
