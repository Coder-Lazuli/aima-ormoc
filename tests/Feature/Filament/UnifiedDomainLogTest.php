<?php

use App\Enums\BloodBatchAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStaffRole;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\DomainLogs\DomainLogLinks;
use App\Filament\Facility\Resources\DomainLogs\DomainLogResource;
use App\Filament\Facility\Resources\DomainLogs\Pages\ListDomainLogs;
use App\Models\BloodBatch;
use App\Models\BloodBatchTimeline;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DomainLog;
use App\Services\DomainLogs\DomainLogQuery;
use App\Support\DomainLogSource;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/**
 * R7.5 — the unified domain log.
 *
 * The union under test is read-only, so this file adds rows directly and
 * asserts on projection, scoping, and ordering. `blood_drives` and
 * `blood_drive_timeline` come from the real migrations, so the `action` enum
 * and the `recorded_by`/`partner_bsf_id` foreign keys are enforced.
 */
beforeEach(function (): void {
    $this->bank = T::facility('Ormoc Blood Bank');
    $this->otherBank = T::facility('Other Blood Bank');

    $this->staffUser = T::user(T::profile('Staff'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    // The helpers stamp created_by/updated_by with an ADMIN account of the
    // hosting facility, so a partner facility needs one on file too.
    $this->otherStaffUser = T::user(T::profile('Staff'));
    T::staff($this->otherStaffUser, $this->otherBank, 'ADMINISTRATOR');
});

/**
 * R4.2.10: a batch of the sender's for the other facility, with one event on its own timeline.
 */
function batchEventFor(BsfVerified $sender, BsfVerified $destination, BsfStaffAccount $staff, array $event = []): BloodBatch
{
    $batch = BloodBatch::query()->create([
        'id' => (string) Str::uuid(),
        'from_verified_bsf_id' => $sender->getKey(),
        'target_kind' => 'FACILITY',
        'destination_bsf_id' => $destination->bsf_id,
        'status' => 'OPEN',
        'created_by' => $staff->getKey(),
        'updated_by' => $staff->getKey(),
    ]);

    BloodBatchTimeline::query()->create([
        'blood_batch_id' => $batch->getKey(),
        'action' => BloodBatchAction::Created,
        'recorded_by' => $staff->getKey(),
        'description' => 'Batch created.',
        'occured_at' => now(),
        ...$event,
    ]);

    return $batch;
}

function driveFor(BsfVerified $host): int
{
    return DB::table('blood_drives')->insertGetId([
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0042,
        'venue_longitude' => 124.6113,
        'complete_address' => 'Ormoc City Hall, Ormoc City, Leyte',
        'start' => now()->addMonth(),
        'end' => now()->addMonth()->addDay(),
        'headed_by_verified_bsf' => $host->id,
        // The migrated table makes this a real foreign key to the ADMIN staff
        // account that beforeEach creates for the hosting facility.
        'created_by' => BsfStaffAccount::query()
            ->where('bsf_verified_id', $host->id)
            ->value('id'),
    ]);
}

/**
 * R5.3's `blood_drive_timeline` has no `BloodDriveAction` enum in the codebase
 * yet (R5.3's write side is unimplemented), so the action values are written
 * as literals here rather than reaching into a future enum. The migrated
 * `action` column still constrains them, so a typo fails the insert.
 */
function driveTimelineRow(
    int $driveId,
    string $action,
    BsfStaffAccount $recordedBy,
    ?BsfVerified $partner = null,
    ?string $createdAt = null,
): void {
    DB::table('blood_drive_timeline')->insert([
        'blood_drive_id' => $driveId,
        'action' => $action,
        'description' => "Drive {$action}",
        'recorded_by' => $recordedBy->id,
        'partner_bsf_id' => $partner?->id,
        'created_at' => $createdAt ?? now()->subHour(),
    ]);
}

function unitTimelineRow(string $serial, BsfVerified $atTime, ?string $recordedBy, array $overrides = []): void
{
    DB::table('blood_unit_timeline')->insert(array_merge([
        'blood_id' => $serial,
        'action' => 'STORED',
        'recorded_by' => $recordedBy,
        'bsf_verified_id_at_time' => $atTime->id,
        'description' => 'Unit stored',
        'occured_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ], $overrides));
}

function loggedAttemptFor(BsfVerified $bank, array $overrides = []): int
{
    $donor = T::donor(T::profile('Donor'));

    return DB::table('donation_attempts')->insertGetId(array_merge([
        'donor_id' => $donor->id,
        'blood_bank_id' => $bank->id,
        'status' => DonationAttemptStatus::WaitingInterview->value,
        // The migrated table makes these real foreign keys to the ADMIN staff
        // account that beforeEach creates for the hosting facility.
        'created_by' => BsfStaffAccount::query()
            ->where('bsf_verified_id', $bank->id)
            ->value('id'),
        'updated_by' => BsfStaffAccount::query()
            ->where('bsf_verified_id', $bank->id)
            ->value('id'),
        'version' => 1,
    ], $overrides));
}

function requestUnitTimelineRow(BsfVerified $requesting, BsfStaffAccount $staff, array $overrides = []): void
{
    $request = T::request($requesting, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::Pending->value);

    DB::table('request_unit_timeline')->insert(array_merge([
        'blood_request_id' => $request->getKey(),
        'request_unit_id' => $slot->id,
        'action' => RequestUnitAction::ScreeningUnit->value,
        'recorded_by' => $staff->id,
        'description' => 'Slot linked',
        'occured_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ], $overrides));
}

it('carries an event of the request itself to the requesting facility only, subject Request (R7.4, R7.5, B68)', function (): void {
    $request = T::request($this->bank, $this->staff);
    DB::table('request_unit_timeline')->insert([
        'blood_request_id' => $request->getKey(),
        'request_unit_id' => null,
        'action' => RequestUnitAction::Published->value,
        'recorded_by' => $this->staff->id,
        'description' => 'Published to the network.',
        'occured_at' => now()->subHour(),
    ]);

    $feed = fn(BsfVerified $bank) => DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($bank->id), 'domain_logs')
        ->get();

    expect($feed($this->bank))->toHaveCount(1)
        ->and($feed($this->bank)->first()->subjectLabel())->toStartWith('Request #')
        ->and($feed($this->otherBank))->toHaveCount(0);
});

it('merges all five sources into one feed ordered by occurred-at', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, ['occured_at' => now()->subDays(3)]);

    $attempt = loggedAttemptFor($this->bank);
    DB::table('donation_attempt_timeline')->insert([
        'donation_attempt_id' => $attempt,
        'action' => DonationAction::Applied->value,
        'description' => 'Applied',
        'recorded_by' => $this->staff->id,
        'occured_at' => now()->subDay(),
        'created_at' => now()->subDay(),
    ]);

    requestUnitTimelineRow($this->bank, $this->staff, ['occured_at' => now()->subHours(6)]);

    batchEventFor($this->bank, $this->otherBank, $this->staff, ['occured_at' => now()->subHour()]);

    driveTimelineRow(
        driveFor($this->bank),
        'CREATED',
        $this->staff,
        createdAt: now(),
    );

    $rows = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->orderBy('occured_at', 'desc')
        ->get();

    expect($rows)->toHaveCount(5)
        ->and($rows->pluck('source')->all())->toBe([
            DomainLogSource::BloodDrive->value,
            DomainLogSource::BloodBatch->value,
            DomainLogSource::RequestUnit->value,
            DomainLogSource::DonationAttempt->value,
            DomainLogSource::BloodUnit->value,
        ]);
});

it('keeps the newest few of each source so the dashboard\'s latest entries are the feed\'s own latest (R7.5)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $attempt = loggedAttemptFor($this->bank);
    $driveId = driveFor($this->bank);

    // Six rows in each of four sources, each source's newest interleaved with the others'.
    foreach (range(1, 6) as $i) {
        unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, ['occured_at' => now()->subHours($i * 4)]);
        DB::table('donation_attempt_timeline')->insert([
            'donation_attempt_id' => $attempt,
            'action' => DonationAction::Applied->value,
            'description' => 'Applied',
            'recorded_by' => $this->staff->id,
            'occured_at' => now()->subHours($i * 4 + 1),
            'created_at' => now(),
        ]);
        requestUnitTimelineRow($this->bank, $this->staff, ['occured_at' => now()->subHours($i * 4 + 2)]);
        driveTimelineRow($driveId, 'CREATED', $this->staff, createdAt: now()->subHours($i * 4 + 3));
    }

    $latest = fn(?int $keep) => DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id, $keep), 'domain_logs')
        ->orderByDesc('occured_at')
        ->limit(5)
        ->pluck('log_uid')
        ->all();

    expect($latest(5))->toBe($latest(null))->toHaveCount(5);
});

it('dates a blood drive row by its created-at, never a stored occurred-at', function (): void {
    // R7.5: this table never backdates, so the union aliases created_at rather
    // than storing a permanent duplicate column. Asserting the projected value
    // against created_at is what pins the alias.
    $drive = driveFor($this->bank);
    $createdAt = now()->subDays(2);

    driveTimelineRow($drive, 'CREATED', $this->staff, createdAt: $createdAt);

    $row = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->sole();

    expect($row->source)->toBe(DomainLogSource::BloodDrive->value)
        ->and($row->occured_at->timestamp)->toBe($createdAt->timestamp)
        ->and(Schema::hasColumn('blood_drive_timeline', 'occured_at'))->toBeFalse();
});

it('sorts a backdated entry by when it happened, not when it was typed', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    // Typed now, but it happened a week ago. This is the whole reason the
    // sources carry a split occured_at/created_at.
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, [
        'occured_at' => now()->subWeek(),
        'created_at' => now(),
    ]);

    $attempt = loggedAttemptFor($this->bank);
    DB::table('donation_attempt_timeline')->insert([
        'donation_attempt_id' => $attempt,
        'action' => DonationAction::Applied->value,
        'description' => 'Applied',
        'recorded_by' => $this->staff->id,
        'occured_at' => now()->subDay(),
        'created_at' => now()->subDay(),
    ]);

    $rows = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->orderBy('occured_at', 'desc')
        ->get();

    // The backdated row sorts last despite being entered last.
    expect($rows->pluck('source')->all())->toBe([
        DomainLogSource::DonationAttempt->value,
        DomainLogSource::BloodUnit->value,
    ]);
});

it('scopes blood unit rows by bsf_verified_id_at_time, not the current custodian', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    // Recorded while the OTHER facility held it, so it must not surface here
    // even though this bank holds the unit now.
    unitTimelineRow($unit->serial_number, $this->otherBank, $this->staff->id, ['occured_at' => now()]);

    $rows = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->get();

    expect($rows)->toHaveCount(0);
});

it('scopes donation attempt rows through the attempt own blood bank', function (): void {
    $attempt = loggedAttemptFor($this->otherBank);
    DB::table('donation_attempt_timeline')->insert([
        'donation_attempt_id' => $attempt,
        'action' => DonationAction::Applied->value,
        'description' => 'Applied',
        'recorded_by' => $this->staff->id,
        'occured_at' => now(),
        'created_at' => now(),
    ]);

    $mine = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->get();

    $theirs = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->otherBank->id), 'domain_logs')
        ->get();

    expect($mine)->toHaveCount(0)
        ->and($theirs)->toHaveCount(1);
});

it('scopes request unit rows to the requesting facility only', function (): void {
    // The requesting facility sees its own request's log.
    requestUnitTimelineRow($this->bank, $this->staff, ['occured_at' => now()]);

    expect(
        DomainLog::query()->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')->get()
    )->toHaveCount(1);

    // A different facility does not, even as a peer in the same network.
    expect(
        DomainLog::query()->fromSub(DomainLogQuery::unionFor($this->otherBank->id), 'domain_logs')->get()
    )->toHaveCount(0);
});

it('shows the host facility every row of their own drives', function (): void {
    $drive = driveFor($this->bank);

    // The full management history, including the actions a partner never sees.
    foreach (['CREATED', 'BSF_INVITED', 'VENUE_CHANGED', 'CANCELLED'] as $action) {
        driveTimelineRow($drive, $action, $this->staff, partner: $this->otherBank);
    }

    $rows = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->get();

    expect($rows)->toHaveCount(4)
        ->and($rows->pluck('action')->sort()->values()->all())
        ->toBe(['BSF_INVITED', 'CANCELLED', 'CREATED', 'VENUE_CHANGED']);
});

it('shows a partner facility only their own accept, decline, and withdraw rows', function (): void {
    $drive = driveFor($this->otherBank);

    // The host's own management of the drive, including an invitation naming
    // this facility — none of which the partner may see.
    foreach (['CREATED', 'VENUE_CHANGED', 'BSF_INVITED', 'CANCELLED'] as $action) {
        driveTimelineRow($drive, $action, $this->staff, partner: $this->bank);
    }

    // The partner's own decisions, which they must see.
    foreach (['INVITED_BSF_ACCEPTED', 'INVITED_BSF_DECLINED', 'INVITED_BSF_WITHDRAWN'] as $action) {
        driveTimelineRow($drive, $action, $this->staff, partner: $this->bank);
    }

    $rows = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->get();

    expect($rows)->toHaveCount(3)
        ->and($rows->pluck('action')->sort()->values()->all())->toBe([
            'INVITED_BSF_ACCEPTED',
            'INVITED_BSF_DECLINED',
            'INVITED_BSF_WITHDRAWN',
        ]);
});

it('keeps a partner facility out of another partner facility decisions', function (): void {
    // A third facility was also invited. Its decision rows name it in
    // partner_bsf_id, so they are not this facility's own rows to read.
    $drive = driveFor($this->otherBank);

    driveTimelineRow($drive, 'INVITED_BSF_ACCEPTED', $this->staff, partner: $this->bank);
    driveTimelineRow($drive, 'INVITED_BSF_ACCEPTED', $this->staff, partner: T::facility('Third Blood Bank'));

    $rows = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->get();

    expect($rows)->toHaveCount(1);
});

it('hides a drive from a facility with no relationship to it at all', function (): void {
    driveTimelineRow(driveFor($this->otherBank), 'CREATED', $this->staff);

    expect(
        DomainLog::query()->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')->get()
    )->toHaveCount(0);
});

it('carries no correction field at all on a blood drive row', function (): void {
    // This source has no void and no backdate concept, so all four pass NULL.
    driveTimelineRow(driveFor($this->bank), 'CREATED', $this->staff);

    $row = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->sole();

    expect($row->voided_at)->toBeNull()
        ->and($row->voided_by)->toBeNull()
        ->and($row->deferral_timeline_voided_at)->toBeNull()
        ->and($row->deferral_timeline_voided_by)->toBeNull()
        ->and($row->correctionLabel())->toBeNull();
});

it('passes each source own correction fields through, NULL where it has none', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, [
        'occured_at' => now()->subMinutes(30),
        'voided_at' => now(),
        'voided_by' => $this->staff->id,
    ]);

    $attempt = loggedAttemptFor($this->bank);
    DB::table('donation_attempt_timeline')->insert([
        'donation_attempt_id' => $attempt,
        'action' => DonationAction::Deferred->value,
        'description' => 'Deferred',
        'recorded_by' => $this->staff->id,
        'deferral_timeline_voided_at' => now(),
        'deferral_timeline_voided_by' => $this->staff->id,
        'occured_at' => now()->subMinutes(10),
        'created_at' => now()->subMinutes(10),
    ]);

    requestUnitTimelineRow($this->bank, $this->staff, ['occured_at' => now()]);

    $rows = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->get()
        ->keyBy('source');

    // R4.2.8's general void, only on the blood unit source.
    expect($rows[DomainLogSource::BloodUnit->value]->voided_at)->not->toBeNull()
        ->and($rows[DomainLogSource::BloodUnit->value]->deferral_timeline_voided_at)->toBeNull();

    // R4.2.4's deferral-lift void, only on the attempt source.
    expect($rows[DomainLogSource::DonationAttempt->value]->deferral_timeline_voided_at)->not->toBeNull()
        ->and($rows[DomainLogSource::DonationAttempt->value]->voided_at)->toBeNull();

    // Request-unit entries have no correction concept at all.
    expect($rows[DomainLogSource::RequestUnit->value]->voided_at)->toBeNull()
        ->and($rows[DomainLogSource::RequestUnit->value]->deferral_timeline_voided_at)->toBeNull();
});

it('distinguishes the two correction mechanisms rather than collapsing them', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, [
        'occured_at' => now()->subMinutes(20),
        'voided_at' => now(),
    ]);

    $attempt = loggedAttemptFor($this->bank);
    DB::table('donation_attempt_timeline')->insert([
        'donation_attempt_id' => $attempt,
        'action' => DonationAction::Deferred->value,
        'description' => 'Deferred',
        'recorded_by' => $this->staff->id,
        'deferral_timeline_voided_at' => now(),
        'occured_at' => now()->subMinutes(10),
        'created_at' => now()->subMinutes(10),
    ]);

    requestUnitTimelineRow($this->bank, $this->staff, ['occured_at' => now()]);

    $rows = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->get()
        ->keyBy('source');

    // A general backdated correction and a lifted deferral are different facts.
    expect($rows[DomainLogSource::BloodUnit->value]->correctionLabel())->toBe('corrected')
        ->and($rows[DomainLogSource::DonationAttempt->value]->correctionLabel())->toBe('deferral lifted')
        ->and($rows[DomainLogSource::RequestUnit->value]->correctionLabel())->toBeNull();
});

it('gives every row a key that is unique across the union', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, ['occured_at' => now()->subHour()]);

    $attempt = loggedAttemptFor($this->bank);
    DB::table('donation_attempt_timeline')->insert([
        'donation_attempt_id' => $attempt,
        'action' => DonationAction::Applied->value,
        'description' => 'Applied',
        'recorded_by' => $this->staff->id,
        'occured_at' => now(),
        'created_at' => now(),
    ]);

    $uids = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->pluck('log_uid');

    // Each source counts ids from 1, so a bare id would collide across them.
    // Asserted by shape and uniqueness rather than by literal id, so the test
    // does not depend on where each table's autoincrement happens to start.
    expect($uids)->toHaveCount(2)
        ->and($uids->unique())->toHaveCount(2)
        ->and($uids->filter(fn(string $uid): bool => str_starts_with($uid, 'bu-')))->toHaveCount(1)
        ->and($uids->filter(fn(string $uid): bool => str_starts_with($uid, 'da-')))->toHaveCount(1);
});

it('offers a source filter that covers every source the union returns', function (): void {
    // The filter is driven off the enum, so the two cannot drift: every case
    // is a real select and every select is offered as a filter option.
    $drive = driveFor($this->bank);

    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, ['occured_at' => now()]);

    DB::table('donation_attempt_timeline')->insert([
        'donation_attempt_id' => loggedAttemptFor($this->bank),
        'action' => DonationAction::Applied->value,
        'description' => 'Applied',
        'recorded_by' => $this->staff->id,
        'occured_at' => now(),
        'created_at' => now(),
    ]);

    requestUnitTimelineRow($this->bank, $this->staff, ['occured_at' => now()]);
    driveTimelineRow($drive, 'CREATED', $this->staff, createdAt: now());
    batchEventFor($this->bank, $this->otherBank, $this->staff);

    $selectable = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->distinct()
        ->pluck('source')
        ->sort()
        ->values()
        ->all();

    $offered = collect(DomainLogSource::cases())
        ->map(fn(DomainLogSource $source): string => $source->value)
        ->sort()
        ->values()
        ->all();

    expect($selectable)->toBe($offered);
});

it('reads no rows at all when no facility is in scope', function (): void {
    // Fails closed: a missing tenant must yield an empty log, never an
    // unscoped one covering every facility in the network. A drive row is
    // included because its scope is the two-part clause, the one shape a naive
    // outer WHERE would have widened.
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, ['occured_at' => now()]);
    driveTimelineRow(driveFor($this->bank), 'CREATED', $this->staff, createdAt: now());

    expect(
        DomainLog::query()->fromSub(DomainLogQuery::unionFor(null), 'domain_logs')->get()
    )->toHaveCount(0);
});

it('denies a viewer who holds no staff account', function (): void {
    $donorUser = T::user(T::profile('NoStaff'));

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Auth::guard('facility')->login($donorUser);

    expect(DomainLogResource::canViewAny())->toBeFalse();
});

it('denies a staff-role account, since v13 scopes the log to a BSF admin', function (): void {
    // R7.5 says "a BSF admin", narrower than R7.4's "BSF staff". With the drive
    // source in the union this is load-bearing: the host clause of R5.3's
    // visibility rule would otherwise hand a STAFF account the whole drive
    // management history that R5.3 gates behind ADMINISTRATOR.
    $staffUser = T::user(T::profile('PlainStaff'));
    T::staff($staffUser, $this->bank, 'STAFF');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Auth::guard('facility')->login($staffUser);

    expect($staffUser->refresh()->bsfStaffAccount)->not->toBeNull()
        ->and(DomainLogResource::canViewAny())->toBeFalse();
});

it('allows a facility administrator through', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Auth::guard('facility')->login($this->staffUser);

    expect($this->staff->role)->toBe(BsfStaffRole::Administrator->value)
        ->and(DomainLogResource::canViewAny())->toBeTrue();
});

it('renders the list end to end through the Filament stack', function (): void {
    // Drives the real resource -> table -> union -> query path, including
    // pagination, so a column the table renders but the union does not project
    // fails here rather than in production. Runs on the hand-rolled schema
    // (created in beforeEach), so it proves wiring, not the migration.
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Auth::guard('facility')->login($this->staffUser);
    // After the login: Filament::setTenant dispatches TenantSet, which requires
    // an authenticated user on the panel's guard.
    Filament::setTenant($this->bank);

    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, ['occured_at' => now()]);
    driveTimelineRow(driveFor($this->bank), 'CREATED', $this->staff, createdAt: now());

    Livewire::test(ListDomainLogs::class)
        ->assertOk()
        ->assertTableColumnExists('occured_at')
        ->assertTableColumnExists('source')
        ->assertTableColumnExists('action')
        ->assertTableColumnExists('description')
        ->assertCanRenderTableColumn('source')
        ->assertSee('Unit stored')
        ->assertSee('Blood unit')
        ->assertSee('Blood drive');
});

it('opens the row on its subject and shows the subject beneath the description (B62)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Auth::guard('facility')->login($this->staffUser);
    Filament::setTenant($this->bank);

    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, ['occured_at' => now()]);

    $log = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->where('source', DomainLogSource::BloodUnit->value)
        ->firstOrFail();

    $table = Livewire::test(ListDomainLogs::class)
        ->assertTableColumnDoesNotExist('subject')
        ->assertTableColumnDoesNotExist('recordedBy.user.name')
        ->assertTableColumnHasDescription('occured_at', $this->staffUser->name, $log)
        ->assertTableColumnHasDescription('description', $log->subjectLabel(), $log);

    expect($table->instance()->getTable()->getRecordUrl($log))
        ->not->toBeNull()
        ->toBe(DomainLogLinks::subject($log));
});

it('eager loads the recorder relation so the table does not query per row', function (): void {
    // The Occurred column renders recordedBy.user as its description. Without
    // an explicit with() that is two queries per rendered row, which at the
    // table's 25-100 rows per page is 50-200 extra queries. Asserted on
    // relationLoaded rather than a query count, so it cannot go flaky.
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, ['occured_at' => now()]);

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Auth::guard('facility')->login($this->staffUser);
    Filament::setTenant($this->bank);

    $rows = DomainLogResource::getEloquentQuery()->get();

    expect($rows)->not->toBeEmpty()
        ->and($rows->every(fn(DomainLog $row): bool => $row->relationLoaded('recordedBy')))->toBeTrue()
        ->and($rows->every(fn(DomainLog $row): bool => $row->recordedBy->relationLoaded('user')))->toBeTrue();
});

it('resolves the recorder name through the subquery projection', function (): void {
    // recordedBy is a belongsTo reached from a column the union projects, not
    // a table the model owns. This guards the relation actually resolving
    // rather than rendering an empty cell.
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Auth::guard('facility')->login($this->staffUser);
    Filament::setTenant($this->bank);

    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    unitTimelineRow($unit->serial_number, $this->bank, $this->staff->id, ['occured_at' => now()]);

    $row = DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($this->bank->id), 'domain_logs')
        ->with('recordedBy.user')
        ->firstOrFail();

    expect($row->recordedBy)->not->toBeNull()
        ->and($row->recordedBy->user)->not->toBeNull();
});

it('honours a user-initiated column sort', function (): void {
    // Regression: an orderBy applied in getEloquentQuery() is prepended to the
    // user's chosen sort, which silently makes every header click a no-op.
    // The resource must leave ordering to the table's defaultSort.
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    Auth::guard('facility')->login($this->staffUser);
    Filament::setTenant($this->bank);

    Livewire::test(ListDomainLogs::class)
        ->assertTableColumnExists('occured_at')
        ->sortTable('occured_at', 'asc');

    $sql = DomainLogResource::getEloquentQuery()->toSql();

    expect($sql)->not->toContain('order by');
});

it('reads a batch\'s own events as the sender\'s, and no one else\'s (R4.2.10, R7.4, R7.5)', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);

    $batch = batchEventFor($this->bank, $this->otherBank, $this->staff, [
        'action' => BloodBatchAction::Dispatched,
        'description' => '2 units handed to a courier.',
    ]);

    $feed = fn(BsfVerified $facility) => DomainLog::query()
        ->fromSub(DomainLogQuery::unionFor($facility->id), 'domain_logs')
        ->ofSource(DomainLogSource::BloodBatch)
        ->get();

    $row = $feed($this->bank)->sole();

    expect($row->subject_ref)->toBe($batch->getKey())
        // The facility it is for reads it through its own Inbound page, not the sender's log; a third facility never.
        ->and($feed($this->otherBank))->toHaveCount(0)
        ->and($feed(T::facility('Third Blood Bank')))->toHaveCount(0);
});
