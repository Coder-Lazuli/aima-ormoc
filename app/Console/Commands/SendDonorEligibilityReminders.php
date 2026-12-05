<?php

namespace App\Console\Commands;

use App\Enums\DonationAttemptStatus;
use App\Models\Donor;
use App\Services\Donors\EligibilityReminderService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class SendDonorEligibilityReminders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'donors:remind-eligibility';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send due eligibility reminders to active donors';

    /**
     * Execute the console command.
     */
    public function handle(EligibilityReminderService $reminders): int
    {
        $sent = 0;

        // Only donors who can be due: a completed donation behind them (R6.3 leaves first-time donors
        // out) and eligible by tomorrow, which holds from the day before their date and for as long as
        // the 30-day follow-up can still apply. remind() re-checks everything under its own lock, so
        // this only narrows the work, it never decides who is reminded.
        $due = Donor::query()
            ->select('donors.id')
            ->whereHas('donationAttempts', fn (Builder $query): Builder => $query->where('status', DonationAttemptStatus::Donated->value))
            ->eligibleOn(now()->addDay())
            ->whereHas('user.donorAccount', fn (Builder $query): Builder => $query->active());

        foreach ($due->lazyById(200, 'donors.id', 'id') as $donor) {
            $sent += (int) $reminders->remind($donor->id);
        }

        $reminders->dispatchPendingContacts();

        $this->info("Sent {$sent} eligibility reminder(s).");

        return Command::SUCCESS;
    }
}
