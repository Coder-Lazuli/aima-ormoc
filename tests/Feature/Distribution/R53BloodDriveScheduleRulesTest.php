<?php

use App\Actions\CancelBloodDriveAction;
use App\Actions\CreateBloodDriveAction;
use App\Actions\UpdateBloodDriveAction;
use App\Models\BloodDrive;
use App\Models\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.3 (drafted, not yet confirmed) - a drive is announced ahead of time, 1 to 24 hours
| long, and nothing about it can be changed once it has started; cancelling is the only
| option left.
|
| Boundaries are asserted on both sides, because a rule that is off by one minute still
| looks right in a happy-path test.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 20, 9, 30, 15));

    T::seedReferenceData();

    $this->bank = T::facility('Host Bank');
    $this->admin = T::staff(T::user(T::profile('Host', 'Admin')), $this->bank, 'ADMINISTRATOR');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function scheduleDetails(Carbon $start, Carbon $end, array $overrides = []): array
{
    return [
        'start' => $start,
        'end' => $end,
        'venue_name' => 'Ormoc City Hall',
        'venue_latitude' => 11.0059,
        'venue_longitude' => 124.6075,
        'complete_address' => 'Rizal St, Ormoc City, Leyte',
        ...$overrides,
    ];
}

function scheduleCreate(Carbon $start, Carbon $end): BloodDrive
{
    return app(CreateBloodDriveAction::class)->handle(test()->bank, scheduleDetails($start, $end), test()->admin);
}

function scheduleUpdate(BloodDrive $drive, array $data): BloodDrive
{
    return app(UpdateBloodDriveAction::class)->handle($drive, $data, test()->admin);
}

it('refuses a start in the past and accepts one in the current minute (R5.3)', function (): void {
    expect(fn () => scheduleCreate(now()->subMinute(), now()->addHours(2)))
        ->toThrow(ValidationException::class, 'cannot start in the past');

    // 09:30:15 now: 09:30:00 is the same minute, so it is not in the past.
    $drive = scheduleCreate(Carbon::create(2026, 10, 20, 9, 30, 0), Carbon::create(2026, 10, 20, 11, 30, 0));

    expect($drive->exists)->toBeTrue();
});

it('requires at least 1 hour: 59 minutes is refused and 60 is accepted (R5.3)', function (): void {
    $start = now()->addDay()->setTime(8, 0);

    expect(fn () => scheduleCreate($start, $start->copy()->addMinutes(59)))
        ->toThrow(ValidationException::class, 'at least 1 hour');

    expect(scheduleCreate($start, $start->copy()->addMinutes(60))->exists)->toBeTrue();
});

it('allows at most 24 hours: 24h 01m is refused and 24h is accepted, and a drive may run overnight (R5.3)', function (): void {
    $start = now()->addDay()->setTime(20, 0);

    expect(fn () => scheduleCreate($start, $start->copy()->addHours(24)->addMinute()))
        ->toThrow(ValidationException::class, 'at most 24 hours');

    $overnight = scheduleCreate($start, $start->copy()->addHours(6));

    expect($overnight->end->toDateString())->not->toBe($overnight->start->toDateString());
    expect(scheduleCreate($start->copy()->addDays(2), $start->copy()->addDays(2)->addHours(24))->exists)->toBeTrue();
});

it('refuses an end that is not after the start (R5.3)', function (): void {
    $start = now()->addDay()->setTime(8, 0);

    expect(fn () => scheduleCreate($start, $start->copy()->subHour()))
        ->toThrow(ValidationException::class, 'must be after the start')
        ->and(fn () => scheduleCreate($start, $start->copy()))
        ->toThrow(ValidationException::class, 'must be after the start');
});

it('applies the same rules when a drive is postponed (R5.3)', function (): void {
    $start = now()->addDays(3)->setTime(8, 0);
    $drive = scheduleCreate($start, $start->copy()->addHours(8));

    expect(fn () => scheduleUpdate($drive, ['start' => now()->subMinute(), 'end' => now()->addHours(3)]))
        ->toThrow(ValidationException::class, 'cannot start in the past')
        ->and(fn () => scheduleUpdate($drive, ['start' => $start, 'end' => $start->copy()->addMinutes(30)]))
        ->toThrow(ValidationException::class, 'at least 1 hour')
        ->and(fn () => scheduleUpdate($drive, ['end' => $start->copy()->addHours(25)]))
        ->toThrow(ValidationException::class, 'at most 24 hours');

    $moved = scheduleUpdate($drive, ['start' => $start->copy()->addDay(), 'end' => $start->copy()->addDay()->addHours(6)]);

    expect($moved->start->equalTo($start->copy()->addDay()))->toBeTrue();
});

it('refuses every change once the drive has started, cancelling included (R5.3)', function (): void {
    $start = now()->addHours(2);
    $drive = scheduleCreate($start, $start->copy()->addHours(6));

    $this->travelTo($start->copy()->addMinutes(10));

    $started = $drive->fresh();

    expect($started->hasStarted())->toBeTrue()
        ->and($started->isFinished())->toBeFalse()
        // the schedule, the venue and the organization partners, each on its own
        ->and(fn () => scheduleUpdate($started, ['end' => $start->copy()->addHours(7)]))
        ->toThrow(ValidationException::class, 'can no longer be changed')
        ->and(fn () => scheduleUpdate($started, ['venue_name' => 'Somewhere else']))
        ->toThrow(ValidationException::class, 'can no longer be changed')
        ->and(fn () => scheduleUpdate($started, ['organization_partners' => ['Red Cross']]))
        ->toThrow(ValidationException::class, 'can no longer be changed')
        ->and(fn () => app(CancelBloodDriveAction::class)->cancel($started, $this->admin))
        ->toThrow(ValidationException::class, 'can no longer be cancelled');

    expect($drive->fresh()->venue_name)->toBe('Ormoc City Hall')
        ->and($drive->fresh()->organization_partners)->toBeNull()
        ->and($drive->fresh()->isCancelled())->toBeFalse();
});
it('still lets an upcoming drive change its venue and partners (R5.3)', function (): void {
    $start = now()->addDays(2)->setTime(8, 0);
    $drive = scheduleCreate($start, $start->copy()->addHours(8));

    $changed = scheduleUpdate($drive, ['venue_name' => 'Ormoc Gym', 'organization_partners' => ['Red Cross']]);

    expect($changed->venue_name)->toBe('Ormoc Gym')
        ->and($changed->organization_partners)->toBe(['Red Cross']);
});

it('sends no reminder or reschedule notice for a start in the past, because it is refused first (R5.3, B22)', function (): void {
    $start = now()->addDays(3)->setTime(8, 0);
    $drive = scheduleCreate($start, $start->copy()->addHours(8));

    $before = Notification::query()->count();

    expect(fn () => scheduleCreate(now()->subDay(), now()->addHours(3)))->toThrow(ValidationException::class)
        ->and(fn () => scheduleUpdate($drive, ['start' => now()->subDay(), 'end' => now()->addHours(3)]))->toThrow(ValidationException::class);

    expect(Notification::query()->count())->toBe($before)
        ->and(BloodDrive::query()->count())->toBe(1);
});
