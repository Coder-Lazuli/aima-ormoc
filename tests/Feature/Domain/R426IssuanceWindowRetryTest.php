<?php

use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use Illuminate\Support\Facades\DB;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.6-TAC: the scheduled job uses the same retry/backoff shape as
| `bsf_to_barangay_distance_cache`.
|
| That shape is three things, and only the first two are about waiting: up to 4
| attempts with exponential backoff between them, and a per-row failure that is
| retried and then left for the next run rather than aborting the run. The
| distance-cache job's third ingredient is a 429 trigger, which cannot transfer
| to a job that makes no outbound call.
|
| The case that matters most is the last one. Before this shape existed, a single
| unit whose update threw killed the whole command, so one bad row left every
| other lapsed unit unresolved until the next tick - and with a five-minute
| cadence that is a real gap, not a cosmetic one.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Probe Bank');
    $this->admin = T::staff(T::user(T::profile('Bank', 'Admin')), $this->bank, 'ADMINISTRATOR');
});

/** A unit sitting at ISSUED with its window already closed. */
function lapsedUnit(string $serial): BloodUnit
{
    $test = test();

    // The serial is set rather than left to the factory's UUID, so a test can
    // name the one unit its event listener should act on.
    $unit = T::unit($test->bank, $test->admin, BloodUnitStatus::Issued, [
        'serial_number' => $serial,
        'root_id' => $serial,
    ]);

    $unit->timeline()->create([
        'action' => 'ISSUED',
        'recorded_by' => $test->admin->getKey(),
        'bsf_verified_id_at_time' => $test->bank->getKey(),
        'description' => 'Issued from controlled storage.',
        'occured_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ]);

    return $unit;
}

it('resolves every lapsed unit and reports the count', function (): void {
    lapsedUnit('LAPSED-1');
    lapsedUnit('LAPSED-2');

    $this->artisan('blood-units:resolve-issuance')
        ->expectsOutputToContain('Resolved 2 lapsed issuance window(s)')
        ->assertSuccessful();

    expect(BloodUnit::query()->where('status', BloodUnitStatus::IssuedUnreturned)->count())->toBe(2);
});

it('keeps going and leaves a failing unit behind instead of aborting the run', function (): void {
    $good = lapsedUnit('LAPSED-OK');
    $bad = lapsedUnit('LAPSED-BAD');

    // A constraint the update cannot satisfy, so this unit's resolution throws
    // on every attempt. `version` is an unsigned int and the command writes
    // `version + 1`, so parking it at the column's maximum overflows on write.
    // Everything after it in the run must still resolve.
    DB::table('blood_units')->where('serial_number', $bad->getKey())->update([
        'status' => 'ISSUED',
        'version' => 4294967295,
    ]);

    $this->artisan('blood-units:resolve-issuance')->assertSuccessful();

    expect($good->fresh()->status)->toBe(BloodUnitStatus::IssuedUnreturned);
});

it('retries a failing unit rather than giving up on the first attempt', function (): void {
    $unit = lapsedUnit('LAPSED-FLAKY');

    // Fails the first attempt only, then lets the retry through. A
    // single-attempt implementation would leave this unit at ISSUED, so the
    // assertion below is the retry itself rather than a proxy for it.
    $attempts = 0;

    BloodUnit::updating(function (BloodUnit $record) use (&$attempts): void {
        if ($record->serial_number !== 'LAPSED-FLAKY') {
            return;
        }

        $attempts++;

        if ($attempts === 1) {
            throw new RuntimeException('transient write failure');
        }
    });

    $this->artisan('blood-units:resolve-issuance')->assertSuccessful();

    expect($attempts)->toBeGreaterThan(1)
        ->and($unit->fresh()->status)->toBe(BloodUnitStatus::IssuedUnreturned);
});

it('gives up after four attempts and leaves the unit for the next run', function (): void {
    $unit = lapsedUnit('LAPSED-DEAD');

    // Same bound the distance-cache job uses, asserted rather than assumed.
    $attempts = 0;

    BloodUnit::updating(function () use (&$attempts): void {
        $attempts++;

        throw new RuntimeException('permanent write failure');
    });

    $this->artisan('blood-units:resolve-issuance')
        ->expectsOutputToContain('left for the next run')
        ->assertSuccessful();

    expect($attempts)->toBe(4)
        ->and($unit->fresh()->status)->toBe(BloodUnitStatus::Issued);
});

it('resolves every lapsed unit even when there are more than one page of them (R4.2.6)', function (): void {
    // The job pages by 200; 450 forces three pages, and resolving a unit takes it
    // out of the query it came from.
    foreach (range(1, 450) as $number) {
        lapsedUnit(sprintf('PAGED-%04d', $number));
    }

    $this->artisan('blood-units:resolve-issuance')
        ->expectsOutputToContain('Resolved 450 lapsed issuance window(s)')
        ->assertSuccessful();

    expect(BloodUnit::query()->where('status', BloodUnitStatus::Issued)->count())->toBe(0);
});
