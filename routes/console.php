<?php

use Illuminate\Support\Facades\Schedule;

/*
| How the scheduled jobs are spread over the clock.
|
| `schedule:run` starts every job that is due in a minute one after another, so a slow job holds
| up the ones behind it, and two jobs on the same minute are two jobs on the same tables. Two
| rules keep that from happening:
|
|   - The retention jobs (audit purge and the three anonymizers) are heavy and not urgent. Each
|     gets its own slot in the small hours, an hour or more apart, at a minute that is not a
|     multiple of 5 and not one of 2, 17, 32, 47, so none of them is ever due in the same minute
|     as the frequent jobs below. They also run in the background, so even a long run cannot
|     delay the minute loop. The audit purge and the donor and personnel anonymizers all write
|     to `audits`, which is the other reason they are not on one minute.
|   - The frequent jobs have fixed minutes of their own: issuance every 5 minutes (0, 5, 10…),
|     expiry at 2, 17, 32 and 47.
|
| tests/Feature/ScheduleCollisionTest.php holds these to it.
*/
Schedule::command('audit:purge')->dailyAt('01:11')->runInBackground()->withoutOverlapping();
Schedule::command('patient-data:anonymize')->dailyAt('02:11')->runInBackground()->withoutOverlapping();
Schedule::command('donor-data:anonymize')->dailyAt('03:11')->runInBackground()->withoutOverlapping();
Schedule::command('personnel-data:anonymize')->dailyAt('04:11')->runInBackground()->withoutOverlapping();
// R8.4: unfinished form entries are kept seven days; this deletes the ones past it.
Schedule::command('form-drafts:prune')->dailyAt('05:11')->runInBackground()->withoutOverlapping();

// R4.2.8: a sweep for units nobody has touched. Pages and actions settle an expired
// unit the moment they meet it, so this only has to be frequent enough to keep
// counts and slots tidy. Every 15 minutes, offset to 2,17,32,47 so it never starts in the same
// minute as the issuance-window job below (0,5,10...).
Schedule::command('blood-units:expire')->cron('2-59/15 * * * *')->withoutOverlapping();
// R4.2.6: the return window is 30 minutes, so a daily tick would be useless.
Schedule::command('blood-units:resolve-issuance')->everyFiveMinutes()->withoutOverlapping();
// R5.3-AC1 and R6.3: the day-before reminders are 5PM local events, so they are scheduled at 17:00
// rather than expressed as an interval, and as one entry: the drive round, then the eligibility
// round (a donor told about a drive on the day they become eligible is not told twice). Neither
// has anything to do between 17:00 days. withoutOverlapping() because a slow run must not produce
// a second round. It shares 17:00 with the issuance job, so it runs in the background: sending the
// rounds must not hold up the 30-minute return window's check.
Schedule::command('reminders:evening')->dailyAt('17:00')->timezone('Asia/Manila')->runInBackground()->withoutOverlapping();
