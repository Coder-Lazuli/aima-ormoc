<?php

namespace App\Console\Commands;

use App\Services\BloodUnits\BloodUnitExpiry;
use Illuminate\Console\Command;

class ExpireBloodUnits extends Command
{
    /**
     * R4.2.8 — scheduled job: every non-terminal unit past its expiration
     * becomes TO_DISCARD.
     *
     * The test is a pure comparison against the `expiration` column, the same
     * authority R4.2.7 uses when a unit re-enters tracking. Which units the clock
     * reaches, and how one is settled, live in BloodUnitExpiry, shared with the
     * pages and actions that settle a unit the moment they meet it; this sweep
     * only catches the units nobody has touched.
     *
     * TO_DISCARD is explicitly not terminal: the unit waits there for staff to
     * confirm physical disposal, which is what DISCARDED records.
     */
    protected $signature = 'blood-units:expire';

    protected $description = 'Move every non-terminal blood unit past its expiration to TO_DISCARD';

    public function handle(BloodUnitExpiry $expiry): int
    {
        $expired = 0;

        // chunkById, because settling a unit removes it from this very query: an
        // offset-paged loop would skip the rows that slide into the gap.
        $expiry->pastDue()
            ->chunkById(200, function ($units) use ($expiry, &$expired): void {
                foreach ($units as $unit) {
                    if ($expiry->settle($unit)) {
                        $expired++;
                    }
                }
            }, 'serial_number');

        $this->info("Moved {$expired} blood unit(s) to discard.");

        return Command::SUCCESS;
    }
}
