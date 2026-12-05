<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Throwable;

/**
 * The 5 PM reminders: one scheduled entry for both of R5.3-AC1's and R6.3's evening rounds.
 *
 * Both are "5 PM local, the day before" and both ask the same question of a donor (eligible by a
 * date), so they run together. The drive round goes first, because a donor told about a drive on
 * the day they become eligible is not sent a second message about it (R6.3, see
 * EligibilityReminderService::remind()), and that needs the drive notices to exist already.
 *
 * Each round is its own command and stays runnable on its own. One failing does not stop the
 * other: the failure is reported and the command ends unsuccessfully after both have run.
 */
class SendEveningReminders extends Command
{
    protected $signature = 'reminders:evening';

    protected $description = "Send the 5 PM reminders: tomorrow's blood drives, then donation eligibility";

    /** @var list<string> in the order they run */
    private const ROUNDS = ['blood-drives:remind', 'donors:remind-eligibility'];

    public function handle(): int
    {
        $failed = [];

        foreach (self::ROUNDS as $round) {
            try {
                if ($this->call($round) !== Command::SUCCESS) {
                    $failed[] = $round;
                }
            } catch (Throwable $exception) {
                report($exception);
                $this->error("{$round} failed: {$exception->getMessage()}");
                $failed[] = $round;
            }
        }

        return $failed === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
