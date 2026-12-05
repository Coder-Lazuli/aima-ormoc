<?php

use App\Models\BloodDrive;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3-EX5 - a drive's state is derived from start/end/cancelled_at, and
| nothing about it is stored.
|
| The absence of a status column is the requirement, so it is asserted against
| the schema rather than left implicit: a status column could satisfy every
| accessor here and still let a stale row disagree with the clock.
|
| The clock is frozen because every accessor in this file is a reading of "now".
| The project convention is Carbon::setTestNow() with a reset in afterEach.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 9, 29, 12, 0, 0));

    T::seedReferenceData();

    $this->bank = T::facility('Host Bank');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** A drive with an explicit window, so each test states the instant it means. */
function driveStartingAt(Carbon $start, ?Carbon $end = null): BloodDrive
{
    return BloodDrive::factory()
        ->hostedBy(test()->bank)
        ->create([
            'start' => $start,
            'end' => $end ?? $start->copy()->addHours(8),
        ]);
}

it('has no status column that could disagree with the clock', function (): void {
    // R5.3-EX5: "there is no stored status". If a later migration adds one, this
    // fails rather than letting a stale value quietly outrank the window.
    expect(Schema::hasColumn('blood_drives', 'status'))->toBeFalse();
});

it('reads a drive as upcoming before it starts, ongoing while it runs, and finished after', function (): void {
    $drive = driveStartingAt(Carbon::create(2026, 10, 5, 8, 0, 0));

    // Three instants, one row - the answer follows the clock, not the record.
    expect($drive->isUpcoming())->toBeTrue()
        ->and($drive->isOngoing())->toBeFalse()
        ->and($drive->isFinished())->toBeFalse();

    Carbon::setTestNow(Carbon::create(2026, 10, 5, 12, 0, 0));

    expect($drive->fresh()->isUpcoming())->toBeFalse()
        ->and($drive->fresh()->isOngoing())->toBeTrue()
        ->and($drive->fresh()->isFinished())->toBeFalse();

    Carbon::setTestNow(Carbon::create(2026, 10, 6, 9, 0, 0));

    expect($drive->fresh()->isOngoing())->toBeFalse()
        ->and($drive->fresh()->isFinished())->toBeTrue()
        ->and($drive->fresh()->isNotYetFinished())->toBeFalse();
});

it('treats cancellation as an overlay rather than a fourth state', function (): void {
    // R5.3-EX9/EX11 block cancelling and reverting "once the drive has
    // finished". That is only answerable if a cancelled drive still reports
    // whether it has finished, which it would not if cancellation replaced the
    // time phase instead of sitting on top of it.
    $cancelled = driveStartingAt(Carbon::create(2026, 10, 5, 8, 0, 0));
    $cancelled->update(['cancelled_at' => Carbon::create(2026, 9, 28, 10, 0, 0)]);

    expect($cancelled->fresh()->isCancelled())->toBeTrue()
        ->and($cancelled->fresh()->isUpcoming())->toBeTrue()
        ->and($cancelled->fresh()->isFinished())->toBeFalse()
        ->and($cancelled->fresh()->isNotYetFinished())->toBeTrue();
});

it('still reports a cancelled drive as finished once its window closes', function (): void {
    $cancelled = driveStartingAt(Carbon::create(2026, 9, 20, 8, 0, 0));
    $cancelled->update(['cancelled_at' => Carbon::create(2026, 9, 19, 10, 0, 0)]);

    // The rule that motivates the overlay: after the window, a cancellation
    // can no longer be made or reverted, whatever the cancellation flag says.
    expect($cancelled->fresh()->isCancelled())->toBeTrue()
        ->and($cancelled->fresh()->isFinished())->toBeTrue();
});

it('scopes to the same three phases the accessors read', function (): void {
    $upcoming = driveStartingAt(Carbon::create(2026, 10, 5, 8, 0, 0));
    $ongoing = driveStartingAt(Carbon::create(2026, 9, 29, 8, 0, 0));
    $finished = driveStartingAt(Carbon::create(2026, 9, 25, 8, 0, 0));

    $ids = fn ($drives): array => array_map(
        static fn (BloodDrive $drive): int => $drive->getKey(),
        $drives->all(),
    );

    expect($ids(BloodDrive::query()->upcoming()->get()))->toBe([$upcoming->getKey()])
        ->and($ids(BloodDrive::query()->ongoing()->get()))->toBe([$ongoing->getKey()])
        ->and($ids(BloodDrive::query()->finished()->get()))->toBe([$finished->getKey()])
        // R5.3-EX15: re-validation is scoped to "not yet finished", which
        // includes a cancelled drive that has not finished.
        ->and($ids(BloodDrive::query()->notYetFinished()->get()))->toBe([
            $upcoming->getKey(),
            $ongoing->getKey(),
        ]);
});
