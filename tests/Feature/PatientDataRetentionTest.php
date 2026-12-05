<?php

use App\Models\BsfStaffAccount;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * R2.7 — patient identity lives exclusively on blood_requests, so the
 * scheduled job is a single-table scrub: NULL the four patient name fields
 * once blood_requests.updated_at is more than 10 years old, leaving every
 * other column on the row untouched and touching nothing in audits.
 */ afterEach(function (): void {
    Carbon::setTestNow();
});

function makePatientNames(): array
{
    return [
        'patient_name' => 'Jane Marie Doe Jr',
        // R5.1: the physician who ordered it goes with the patient's name.
        'physician' => 'Dr. Lorna Reyes',
    ];
}

/**
 * A blood_requests row with every NOT NULL column the real migration demands.
 * blood_type, rh_factor and from_verified_bsf_id have no defaults, and
 * from_verified_bsf_id is a foreign key, so a partial insert cannot satisfy the
 * schema however much the test only cares about the patient name fields.
 */
function bloodRequestRow(string $id, array $overrides = []): array
{
    $staff = BsfStaffAccount::factory()->create();

    return array_merge([
        'id' => $id,
        ...makePatientNames(),
        'status' => 'PENDING',
        'blood_type' => 'A',
        'rh_factor' => 'POSITIVE',
        'from_verified_bsf_id' => $staff->bsfVerified->id,
        // requested_by and updated_by are NOT NULL UUID FKs to
        // bsf_staff_accounts, so the row needs a real staff account.
        'requested_by' => $staff->id,
        'updated_by' => $staff->id,
    ], $overrides);
}

it('nulls blood request patient names anchored on updated_at', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 16, 12, 0, 0));
    $stale = (string) Str::uuid();
    $fresh = (string) Str::uuid();
    DB::table('blood_requests')->insert([
        bloodRequestRow($stale, [
            'status' => 'UNITS_ON_SITE',
            'is_emergency' => true,
            'updated_at' => now()->subYears(10)->subMinute(),
        ]),
        bloodRequestRow($fresh, [
            'status' => 'PENDING',
            'is_emergency' => false,
            'updated_at' => now()->subYears(10)->addMinute(),
        ]),
    ]);

    $this->artisan('patient-data:anonymize')->assertSuccessful();

    $staleRow = DB::table('blood_requests')->find($stale);
    $freshRow = DB::table('blood_requests')->find($fresh);
    expect($staleRow->patient_name)->toBeNull()
        ->and($staleRow->physician)->toBeNull()
        ->and($staleRow->physician_personnel_id)->toBeNull()
        ->and($freshRow->physician)->toBe('Dr. Lorna Reyes')
        ->and((string) $staleRow->status)->toBe('UNITS_ON_SITE')
        ->and((string) $staleRow->blood_type)->toBe('A')
        ->and((bool) $staleRow->is_emergency)->toBeTrue()
        ->and($freshRow->patient_name)->toBe('Jane Marie Doe Jr')
        ->and((bool) $freshRow->is_emergency)->toBeFalse();
});

/**
 * The anchor column is blood_requests.updated_at itself, so the scrub must
 * not bump it — otherwise "every other field on the row remains untouched"
 * would be violated and the row's own retention history rewritten.
 */
it('leaves the retention anchor updated_at untouched when scrubbing', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 16, 12, 0, 0));
    $stale = (string) Str::uuid();
    $originalAnchor = now()->subYears(10)->subMinute();
    DB::table('blood_requests')->insert([
        bloodRequestRow($stale, ['updated_at' => $originalAnchor]),
    ]);

    $this->artisan('patient-data:anonymize')->assertSuccessful();

    expect(DB::table('blood_requests')->find($stale)->updated_at)
        ->toBe($originalAnchor->toDateTimeString());
});

it('is idempotent across repeated runs', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 16, 12, 0, 0));
    $stale = (string) Str::uuid();
    DB::table('blood_requests')->insert([
        bloodRequestRow($stale, ['updated_at' => now()->subYears(11)]),
    ]);

    $this->artisan('patient-data:anonymize')->assertSuccessful();
    $this->artisan('patient-data:anonymize')->assertSuccessful();

    expect(DB::table('blood_requests')->find($stale)->patient_name)->toBeNull();
});

/*
| R5.6 (drafted, B166) — a patient on a facility's list goes with the requests that named them: the request's pointer is cleared with
| the name, and the patient's own row, which holds the sex and birthdate, is deleted once no request names it and it was blocked or has
| gone unchanged for 10 years.
*/

function retentionPatientRow(int $facilityId, string $staffId, array $overrides = []): int
{
    return DB::table('patients')->insertGetId([
        'bsf_verified_id' => $facilityId,
        'last_name' => 'DOE',
        'first_name' => 'JANE',
        'sex' => 'FEMALE',
        'birthdate' => '1980-01-01',
        'name' => 'JANE DOE',
        'identity_key' => 'doe|jane|||female|1980-01-01'.uniqid(),
        'created_by' => $staffId,
        ...$overrides,
    ]);
}

it('clears the pointer to the patient with the name, and deletes a patient no request names that was blocked or untouched for 10 years (R5.6)', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 16, 12, 0, 0));
    $staff = BsfStaffAccount::factory()->create();
    $facility = $staff->bsf_verified_id;
    $old = now()->subYears(10)->subDay()->toDateTimeString();

    $namedOld = retentionPatientRow($facility, $staff->id, ['updated_at' => $old]);
    $namedRecent = retentionPatientRow($facility, $staff->id);
    $blockedUnnamed = retentionPatientRow($facility, $staff->id, ['blocked_at' => now()->toDateTimeString()]);
    $staleUnnamed = retentionPatientRow($facility, $staff->id, ['updated_at' => $old]);
    $freshUnnamed = retentionPatientRow($facility, $staff->id);

    $staleRequest = (string) Str::uuid();
    $recentRequest = (string) Str::uuid();
    DB::table('blood_requests')->insert([
        bloodRequestRow($staleRequest, ['patient_id' => $namedOld, 'from_verified_bsf_id' => $facility, 'updated_at' => $old]),
        bloodRequestRow($recentRequest, ['patient_id' => $namedRecent, 'from_verified_bsf_id' => $facility, 'updated_at' => now()->toDateTimeString()]),
    ]);

    $this->artisan('patient-data:anonymize')->assertSuccessful();

    expect(DB::table('blood_requests')->find($staleRequest)->patient_id)->toBeNull()
        ->and(DB::table('blood_requests')->find($recentRequest)->patient_id)->toBe($namedRecent)
        // The old request let go of its patient, who is then spent; the recent one still names theirs.
        ->and(DB::table('patients')->where('id', $namedOld)->exists())->toBeFalse()
        ->and(DB::table('patients')->where('id', $namedRecent)->exists())->toBeTrue()
        ->and(DB::table('patients')->where('id', $blockedUnnamed)->exists())->toBeFalse()
        ->and(DB::table('patients')->where('id', $staleUnnamed)->exists())->toBeFalse()
        ->and(DB::table('patients')->where('id', $freshUnnamed)->exists())->toBeTrue();
});
