<?php

use App\Models\Audit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\FacilityPersonnel;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * R3.8 / R2.6 — personnel names are taken off donation attempts once the person has done nothing
 * for over 10 years (the latest attempt naming them, in any of the five fields), and the roster
 * entries that have served their purpose are deleted with the audit copies of their names.
 */
beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2036, 10, 16, 12, 0, 0));

    $this->admin = BsfStaffAccount::factory()->administrator()->create();
    $this->bankId = $this->admin->bsf_verified_id;
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function retentionPerson(string $name, array $overrides = []): FacilityPersonnel
{
    return FacilityPersonnel::factory()->named($name)->create([
        'bsf_verified_id' => test()->bankId,
        'created_by' => test()->admin->id,
        ...$overrides,
    ]);
}

/** An attempt that started `$yearsAgo` years back (plus `$extraDays`) naming people in the fields given. */
function retentionAttempt(array $fields, int $yearsAgo, int $extraDays = 0): DonationAttempt
{
    $attrs = ['blood_bank_id' => test()->bankId, 'started_at' => now()->subYears($yearsAgo)->subDays($extraDays)];

    foreach ($fields as $column => $person) {
        $attrs[$column] = $person->name;
        $attrs["{$column}_personnel_id"] = $person->id;
    }

    return DonationAttempt::factory()->create($attrs);
}

function runPersonnelRetention(): void
{
    Artisan::call('personnel-data:anonymize');
}

it('takes the names off every attempt of a person whose last activity is over 10 years ago (R3.8)', function (): void {
    $nurse = retentionPerson('Nurse Lagos');
    $first = retentionAttempt(['interviewed_by' => $nurse], 12);
    $last = retentionAttempt(['examined_by' => $nurse, 'collected_by' => $nurse], 10, 1);

    runPersonnelRetention();

    foreach ([$first->fresh(), $last->fresh()] as $attempt) {
        expect($attempt->interviewed_by)->toBeNull()
            ->and($attempt->interviewed_by_personnel_id)->toBeNull()
            ->and($attempt->examined_by)->toBeNull()
            ->and($attempt->examined_by_personnel_id)->toBeNull()
            ->and($attempt->collected_by)->toBeNull()
            ->and($attempt->collected_by_personnel_id)->toBeNull();
    }
});

it('keeps the names on every attempt of a person who was active within 10 years, however old the attempt (R3.8)', function (): void {
    $nurse = retentionPerson('Nurse Lagos');
    $old = retentionAttempt(['interviewed_by' => $nurse], 12);
    $recent = retentionAttempt(['collected_by' => $nurse], 9);

    runPersonnelRetention();

    expect($old->fresh()->interviewed_by)->toBe('NURSE LAGOS')
        ->and($old->fresh()->interviewed_by_personnel_id)->toBe($nurse->id)
        ->and($recent->fresh()->collected_by)->toBe('NURSE LAGOS')
        ->and(FacilityPersonnel::query()->whereKey($nurse->id)->exists())->toBeTrue();
});

it('counts activity in any of the five fields, and only for the person named (R3.8)', function (): void {
    $busy = retentionPerson('Busy Collector');
    $gone = retentionPerson('Gone Interviewer');
    retentionAttempt(['interviewed_by' => $busy], 12);
    retentionAttempt(['collected_by' => $busy], 1);
    $shared = retentionAttempt(['interviewed_by' => $gone, 'collected_by' => $busy], 11);

    runPersonnelRetention();

    $shared = $shared->fresh();

    expect($shared->interviewed_by)->toBeNull()
        ->and($shared->collected_by)->toBe('BUSY COLLECTOR');
});

it('leaves everything else on the attempt as it was, including updated_at and version (R3.8)', function (): void {
    $nurse = retentionPerson('Nurse Lagos');
    $attempt = retentionAttempt(['interviewed_by' => $nurse], 12);
    $before = $attempt->fresh();

    runPersonnelRetention();

    $after = $attempt->fresh();

    expect($after->version)->toBe($before->version)
        ->and($after->updated_at->equalTo($before->updated_at))->toBeTrue()
        ->and($after->status)->toBe($before->status)
        ->and($after->donor_id)->toBe($before->donor_id);
});

it('deletes the entry of an anonymized person without an account, and keeps one tied to an account (R3.8)', function (): void {
    $gone = retentionPerson('Nurse Lagos');
    $account = BsfStaffAccount::factory()->create(['bsf_verified_id' => $this->bankId]);
    $linked = retentionPerson('Staff Member', ['bsf_staff_account_id' => $account->id]);
    retentionAttempt(['interviewed_by' => $gone, 'examined_by' => $linked], 12);

    runPersonnelRetention();

    expect(FacilityPersonnel::query()->whereKey($gone->id)->exists())->toBeFalse()
        ->and(FacilityPersonnel::query()->whereKey($linked->id)->exists())->toBeTrue();
});

it('deletes a removed person once no attempt names them, and keeps one that still is named (R3.8)', function (): void {
    $unused = retentionPerson('Removed Unused', ['blocked_at' => now()->subDay()]);
    $named = retentionPerson('Removed Named', ['blocked_at' => now()->subDay()]);
    retentionAttempt(['interviewed_by' => $named], 2);

    runPersonnelRetention();

    expect(FacilityPersonnel::query()->whereKey($unused->id)->exists())->toBeFalse()
        ->and(FacilityPersonnel::query()->whereKey($named->id)->exists())->toBeTrue();
});

it('deletes an active entry nobody used only after the entry has gone unchanged for 10 years (R3.8)', function (): void {
    $fresh = retentionPerson('Added Lately');
    $stale = retentionPerson('Added Long Ago');
    $stale->forceFill(['updated_at' => now()->subYears(10)->subDay()])->saveQuietly();

    runPersonnelRetention();

    expect(FacilityPersonnel::query()->whereKey($fresh->id)->exists())->toBeTrue()
        ->and(FacilityPersonnel::query()->whereKey($stale->id)->exists())->toBeFalse();
});

it('scrubs the audit copies of a deleted entry and leaves the audit rows (R3.8, R2.6)', function (): void {
    $gone = retentionPerson('Nurse Lagos', ['blocked_at' => now()->subDay()]);
    $kept = retentionPerson('Nurse Kept');
    $audits = app(AuditService::class);

    $goneAudit = $audits->record(code: 'PERSONNEL_RENAMED', subjectType: 'facility_personnel', subjectId: $gone->id, description: 'Renamed Nurse Lagoss to Nurse Lagos', details: ['from' => 'Nurse Lagoss', 'to' => 'Nurse Lagos'], actor: $this->admin->user);
    $keptAudit = $audits->record(code: 'PERSONNEL_RENAMED', subjectType: 'facility_personnel', subjectId: $kept->id, description: 'Renamed X to Nurse Kept', details: ['to' => 'Nurse Kept'], actor: $this->admin->user);

    runPersonnelRetention();

    $goneAudit = Audit::query()->find($goneAudit->id);
    $keptAudit = Audit::query()->find($keptAudit->id);

    expect($goneAudit)->not->toBeNull()
        ->and($goneAudit->description)->toBeNull()
        ->and($goneAudit->details)->toBeEmpty()
        ->and($goneAudit->subject_id)->toBe($gone->id)
        ->and($keptAudit->description)->toBe('Renamed X to Nurse Kept');
});

/** A blood request made `$yearsAgo` years back (plus `$extraDays`) that names the person as its physician. */
function retentionRequest(FacilityPersonnel $person, int $yearsAgo, int $extraDays = 0): string
{
    $id = (string) Str::uuid();
    $when = now()->subYears($yearsAgo)->subDays($extraDays);

    DB::table('blood_requests')->insert([
        'id' => $id,
        'blood_type' => 'A',
        'rh_factor' => 'POSITIVE',
        'physician' => $person->name,
        'physician_personnel_id' => $person->id,
        'from_verified_bsf_id' => test()->bankId,
        'requested_by' => test()->admin->id,
        'updated_by' => test()->admin->id,
        'requested_at' => $when,
        'updated_at' => $when,
    ]);

    return $id;
}

it('counts a request a person is the physician of as activity, so they and it stay (R3.8, R5.1)', function (): void {
    $doctor = retentionPerson('Dr. Active');
    $oldAttempt = retentionAttempt(['interviewed_by' => $doctor], 12);
    $recent = retentionRequest($doctor, 2);

    runPersonnelRetention();

    expect($oldAttempt->fresh()->interviewed_by)->toBe('DR. ACTIVE')
        ->and(DB::table('blood_requests')->find($recent)->physician)->toBe('DR. ACTIVE')
        ->and(FacilityPersonnel::query()->whereKey($doctor->id)->exists())->toBeTrue();
});

it('takes the name off the requests of a physician whose last activity is over 10 years ago, and deletes their entry (R3.8, R5.1)', function (): void {
    $doctor = retentionPerson('Dr. Gone');
    $request = retentionRequest($doctor, 11);
    $before = DB::table('blood_requests')->find($request);

    runPersonnelRetention();

    $after = DB::table('blood_requests')->find($request);

    expect($after->physician)->toBeNull()
        ->and($after->physician_personnel_id)->toBeNull()
        ->and($after->updated_at)->toBe($before->updated_at)
        ->and(FacilityPersonnel::query()->whereKey($doctor->id)->exists())->toBeFalse();
});

it('does not delete an entry a request still names, however long the entry itself has gone unchanged (R3.8, R5.1)', function (): void {
    $doctor = retentionPerson('Dr. Named');
    $doctor->forceFill(['updated_at' => now()->subYears(10)->subDay()])->saveQuietly();
    retentionRequest($doctor, 1);

    runPersonnelRetention();

    expect(FacilityPersonnel::query()->whereKey($doctor->id)->exists())->toBeTrue();
});
