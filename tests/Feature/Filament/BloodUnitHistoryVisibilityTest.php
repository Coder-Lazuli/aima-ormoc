<?php

use App\Enums\BloodUnitStatus;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Filament\Facility\Resources\BloodUnits\RelationManagers\TimelineRelationManager as UnitTimelineRelationManager;
use App\Filament\Facility\Resources\DonationAttempts\Pages\ViewDonationAttempt;
use App\Filament\Facility\Resources\DonationAttempts\RelationManagers\TimelineRelationManager as AttemptTimelineRelationManager;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Services\DomainLogs\DomainLogQuery;
use App\Support\DomainLogSource;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R7.4 — a blood unit's history is scoped to the periods the viewing facility
| actually held custody of it.
|
| The domain-log feed (DomainLogQuery) has always applied this filter; the
| per-unit drill-down on the record page did not, so the two read paths
| disagreed about who could see which rows. The filter keys on
| `bsf_verified_id_at_time`, which BloodUnitLifecycleService::record() stamps
| from the unit's custodian at insert and never modifies — so it is a
| historical fact and needs no join, and a unit that leaves and comes back
| shows only the new window.
|
| These assert the READ side. That every writer stamps the column correctly is
| owned by the lifecycle service and its own tests; here the rows are written
| directly with the stamp each facility would have received, which is what makes
| it possible to assert the two facilities' windows independently.
|
| The last test guards the sibling that shares the relation-manager base class:
| `donation_attempt_timeline` has no `bsf_verified_id_at_time` column at all, so
| the filter must not live in the base.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->otherBank = T::facility('Other Blood Bank');

    $this->staffUser = T::user(T::profile('Clerk', 'Ormoc'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    $this->otherStaffUser = T::user(T::profile('Clerk', 'Other'));
    $this->otherStaff = T::staff($this->otherStaffUser, $this->otherBank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

/**
 * A timeline row stamped with the facility that held the unit when it was
 * written — the only thing R7.4's filter reads.
 *
 * Named distinctly from the identically-shaped helper in UnifiedDomainLogTest:
 * Pest test files share one function namespace, so a duplicate name would be a
 * fatal error rather than a shadowed function.
 */
function custodyTimelineRow(
    string $serial,
    BsfVerified $atTime,
    BsfStaffAccount $recordedBy,
    string $notes,
    array $overrides = [],
): void {
    DB::table('blood_unit_timeline')->insert(array_merge([
        'blood_id' => $serial,
        'action' => 'STORED',
        'recorded_by' => $recordedBy->id,
        'bsf_verified_id_at_time' => $atTime->id,
        'description' => 'Unit stored',
        'notes' => $notes,
        'occured_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ], $overrides));
}

/** A donation attempt owned by the given facility, written straight to the table. */
function timelineAttemptFor(BsfVerified $bank): int
{
    $donor = T::donor(T::profile('Donor'));

    // The migrated table makes created_by/updated_by real foreign keys to an
    // ADMIN staff account of the hosting facility.
    $staffId = BsfStaffAccount::query()
        ->where('bsf_verified_id', $bank->id)
        ->value('id');

    return DB::table('donation_attempts')->insertGetId([
        'donor_id' => $donor->id,
        'blood_bank_id' => $bank->id,
        'status' => DonationAttemptStatus::WaitingInterview->value,
        'created_by' => $staffId,
        'updated_by' => $staffId,
        'version' => 1,
    ]);
}

it('hides a unit row another facility recorded while it held the unit', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    custodyTimelineRow($unit->serial_number, $this->bank, $this->staff, 'Ormoc intake');
    custodyTimelineRow($unit->serial_number, $this->otherBank, $this->otherStaff, 'Other bank screening');

    $visible = $unit->timeline()->visibleToFacility($this->bank->id)->get();

    expect($visible)->toHaveCount(1)
        ->and($visible->first()->notes)->toBe('Ormoc intake');
});

it('scopes on the custodian at the time of the row, not the current one', function (): void {
    // The unit now sits with the OTHER bank, which is why the receiving
    // facility can open the record at all. Filtering on the unit's current
    // custodian instead of the row's stamp would wrongly show them Ormoc's
    // earlier window and hide their own.
    $unit = T::unit($this->otherBank, $this->otherStaff, BloodUnitStatus::Stored);

    custodyTimelineRow($unit->serial_number, $this->bank, $this->staff, 'Ormoc intake');
    custodyTimelineRow($unit->serial_number, $this->otherBank, $this->otherStaff, 'Other bank screening');

    $theirs = $unit->timeline()->visibleToFacility($this->otherBank->id)->get();

    expect($theirs)->toHaveCount(1)
        ->and($theirs->first()->notes)->toBe('Other bank screening');
});

it('gives each facility only its own window when a unit leaves and comes back', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    // First window: Ormoc, then dispatched — custody stays with the sender in
    // transit (R4.2.7), so the courier-handoff row is stamped Ormoc too.
    custodyTimelineRow($unit->serial_number, $this->bank, $this->staff, 'Ormoc intake', [
        'occured_at' => now()->subDays(3),
    ]);
    custodyTimelineRow($unit->serial_number, $this->bank, $this->staff, 'Dispatched to Other', [
        'occured_at' => now()->subDays(2),
    ]);

    // Second window: the receiver confirms, so its own rows are stamped Other.
    custodyTimelineRow($unit->serial_number, $this->otherBank, $this->otherStaff, 'Received at Other', [
        'occured_at' => now()->subDay(),
    ]);

    $ormoc = $unit->timeline()->visibleToFacility($this->bank->id)->get();
    $other = $unit->timeline()->visibleToFacility($this->otherBank->id)->get();

    expect($ormoc)->toHaveCount(2)
        ->and($other)->toHaveCount(1)
        ->and($other->first()->notes)->toBe('Received at Other');
});

it('shows nothing at all when no facility is in scope', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    custodyTimelineRow($unit->serial_number, $this->bank, $this->staff, 'Ormoc intake');

    // Fails closed, never open. A `where(..., null)` would compile to
    // IS NULL, which on a NOT NULL column happens to match nothing today but
    // silently becomes "no filter" the moment the column is ever nullable.
    expect($unit->timeline()->visibleToFacility(null)->get())->toHaveCount(0);
});

it('leaves the donation attempt timeline unfiltered', function (): void {
    // `donation_attempt_timeline` has no bsf_verified_id_at_time column; its
    // scoping is the attempt's own blood bank. The filter must not have leaked
    // into the base class both timeline relation managers share — a leak shows
    // up here as a query against a column that does not exist, or as a silently
    // empty timeline.
    $attemptId = timelineAttemptFor($this->bank);

    DB::table('donation_attempt_timeline')->insert([
        'donation_attempt_id' => $attemptId,
        'action' => DonationAction::DeferralLifted->value,
        'description' => 'Deferral lifted',
        'recorded_by' => $this->staff->id,
        'occured_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ]);

    Livewire::test(AttemptTimelineRelationManager::class, [
        'ownerRecord' => DonationAttempt::query()->findOrFail($attemptId),
        'pageClass' => ViewDonationAttempt::class,
    ])
        ->assertOk()
        ->assertSee(DonationAction::DeferralLifted->getLabel());
});

it('renders only the viewing facility rows on the unit record', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    custodyTimelineRow($unit->serial_number, $this->bank, $this->staff, 'Ormoc intake note');
    custodyTimelineRow($unit->serial_number, $this->otherBank, $this->otherStaff, 'Other bank screening note');

    Livewire::test(UnitTimelineRelationManager::class, [
        'ownerRecord' => $unit,
        'pageClass' => ViewBloodUnit::class,
    ])
        ->assertOk()
        ->assertActionHidden(TestAction::make('viewEvent')->table($unit->timeline()->where('notes', 'Ormoc intake note')->firstOrFail()))
        ->assertSee('Ormoc intake note')
        ->assertSee('Recorded events while this facility held the blood unit.')
        ->assertDontSee('Other bank screening note');
});

it('agrees with the unified domain log about which rows a facility may see', function (): void {
    // The drift guard this whole file is about. The feed and the drill-down are
    // two independent readers of `bsf_verified_id_at_time` - one an Eloquent
    // scope, one an inline predicate inside a UNION ALL. A shared scope makes
    // them agree today, but nothing stops a later edit to either one alone, and
    // the original defect was precisely that the two disagreed. So this asserts
    // the *outcome* through both, rather than trusting either implementation.
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    custodyTimelineRow($unit->serial_number, $this->bank, $this->staff, 'Ormoc intake', [
        'occured_at' => now()->subDays(3),
    ]);
    custodyTimelineRow($unit->serial_number, $this->otherBank, $this->otherStaff, 'Other bank screening', [
        'occured_at' => now()->subDay(),
    ]);

    // Both sides are reduced to a row count scoped to this one unit, because
    // that is the property R7.4-AC1 actually states. The union projects rows
    // keyed by a hashed uid rather than the timeline's own id, so counting
    // through it is the only comparable form.
    $viaDrillDown = $unit->timeline()->visibleToFacility($this->bank->id)->count();

    $viaFeed = DB::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->where('source', DomainLogSource::BloodUnit->value)
        ->where('subject_ref', $unit->serial_number)
        ->count();

    expect($viaDrillDown)->toBe(1)
        ->and($viaFeed)->toBe(1);
});
