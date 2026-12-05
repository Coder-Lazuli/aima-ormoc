<?php

namespace App\Console\Commands;

use App\Models\BloodDrive;
use App\Services\BloodDrives\BloodDriveNotifier;
use Illuminate\Console\Command;

/**
 * R5.3-AC1: the 5PM day-before reminder.
 *
 * "The same check re-runs fresh at 5PM the day before (not a filtered repeat of
 * the creation-time list)" — so this resolves eligibility again rather than
 * holding anything from creation. A donor who became eligible in between is
 * caught here, which is the whole reason this command exists instead of a queue
 * job scheduled at creation.
 *
 * The window is "tomorrow is the drive's start", read in the application's own
 * timezone: the requirement's `NOW() < start` on the one side and "the day
 * before" on the other are both local dates, and a drive at 00:30 tomorrow is
 * still tomorrow's drive when this fires at 17:00 today.
 *
 * Only upcoming, not-yet-cancelled drives qualify. R5.3-EX5 makes cancellation
 * an overlay rather than a fourth state, but announcing a drive someone has
 * already been told is off would contradict the cancellation they received.
 */
class SendBloodDriveReminders extends Command
{
    protected $signature = 'blood-drives:remind';

    protected $description = "Notify every donor eligible by each of tomorrow's blood drives";

    public function handle(BloodDriveNotifier $notifier): int
    {
        $tomorrow = now()->addDay()->startOfDay();

        $drives = BloodDrive::query()
            ->whereDate('start', $tomorrow)
            ->whereNull('cancelled_at')
            ->orderBy('start')
            ->get();

        foreach ($drives as $drive) {
            $notifier->remindEligibleDonors($drive);
        }

        $this->info(sprintf('Reminded for %d blood drive(s).', $drives->count()));

        return Command::SUCCESS;
    }
}
