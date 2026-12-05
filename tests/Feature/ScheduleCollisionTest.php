<?php

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;

/*
| The scheduled jobs must not share a minute with each other (routes/console.php explains why):
| the retention jobs have a slot each and never fall on a minute a frequent job runs on, and
| any job that has to share a minute runs in the background.
*/

/** @return array<string, Event> keyed by the artisan command, without the php/artisan prefix */
function scheduledJobs(): array
{
    $jobs = [];

    foreach (app(Schedule::class)->events() as $event) {
        $jobs[trim(substr($event->command, strpos($event->command, 'artisan') + strlen('artisan')), " '\"")] = $event;
    }

    return $jobs;
}

/** The minutes of a day (0–1439) the job is due in. */
function minutesOfDay(Event $event): array
{
    $expression = new CronExpression($event->expression);
    $day = Carbon::create(2036, 10, 16, 0, 0, 0);
    $minutes = [];

    for ($minute = 0; $minute < 1440; $minute++) {
        if ($expression->isDue($day->copy()->addMinutes($minute))) {
            $minutes[] = $minute;
        }
    }

    return $minutes;
}

/** The 5 PM reminders: the drive round and the eligibility round, as one entry (R5.3-AC1, R6.3). */
const EVENING_JOB = 'reminders:evening';

const RETENTION_JOBS = ['audit:purge', 'patient-data:anonymize', 'donor-data:anonymize', 'personnel-data:anonymize', 'form-drafts:prune'];

it('gives each retention job a minute of its own, apart from every other job', function (): void {
    $jobs = scheduledJobs();
    $seen = [];

    foreach ($jobs as $command => $event) {
        foreach (minutesOfDay($event) as $minute) {
            $seen[$minute][] = $command;
        }
    }

    foreach (RETENTION_JOBS as $command) {
        expect($jobs)->toHaveKey($command);

        foreach (minutesOfDay($jobs[$command]) as $minute) {
            expect($seen[$minute])->toBe([$command]);
        }
    }
});

it('keeps the retention jobs at least an hour apart, since they write to the same tables', function (): void {
    $jobs = scheduledJobs();
    $minutes = collect(RETENTION_JOBS)->map(fn (string $command): int => minutesOfDay($jobs[$command])[0])->sort()->values();

    foreach ($minutes->slice(1) as $index => $minute) {
        expect($minute - $minutes[$index - 1])->toBeGreaterThanOrEqual(60);
    }
});

it('runs the retention jobs, and the 5 PM reminder that shares a minute with issuance, in the background', function (): void {
    $jobs = scheduledJobs();

    foreach ([...RETENTION_JOBS, EVENING_JOB] as $command) {
        expect($jobs[$command]->runInBackground)->toBeTrue("{$command} should run in the background");
    }
});

it('leaves the frequent jobs on their own minutes', function (): void {
    $jobs = scheduledJobs();
    $expiry = minutesOfDay($jobs['blood-units:expire']);

    expect(collect($expiry)->every(fn (int $minute): bool => $minute % 15 === 2))->toBeTrue()
        ->and(array_intersect($expiry, minutesOfDay($jobs['blood-units:resolve-issuance'])))->toBe([]);
});

it('runs the 5 PM reminders once a day at 17:00 Manila time, as one entry, not every minute (R5.3-AC1, R6.3)', function (): void {
    $jobs = scheduledJobs();

    expect($jobs)->toHaveKey(EVENING_JOB)
        ->not->toHaveKey('donors:remind-eligibility')
        ->not->toHaveKey('blood-drives:remind');

    $minutes = minutesOfDay($jobs[EVENING_JOB]);

    expect($minutes)->toBe([17 * 60])
        ->and($jobs[EVENING_JOB]->timezone)->toBe('Asia/Manila')
        ->and($jobs[EVENING_JOB]->withoutOverlapping)->toBeTrue();
});
