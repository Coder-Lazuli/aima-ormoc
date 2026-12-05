<?php

namespace App\Console\Commands;

use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use App\Services\BloodUnits\IssuanceReturnWindow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * R4.2.6: resolve issuance windows nobody closed.
 *
 * A unit that left storage and was not handed back is not a staff decision
 * waiting on staff — actual clinical administration is outside this system's
 * scope, so the BSF's responsibility ends at the window. The unit settles to
 * ISSUED_UNRETURNED on its own.
 *
 * **The lapse writes a status and no timeline row.** v13's consolidated table
 * gives that row an action cell but leaves it unnamed — every other row names
 * its action, and ISSUED_UNRETURNED sits in the *status* column instead. The
 * schema follows: `blood_units.status` carries the value, `blood_unit_timeline.action`
 * does not. So this command cannot go through the lifecycle service, and the
 * write deliberately mirrors BloodUnitTimelineCorrection::recomputeStatus()
 * instead: `version` bumped, `updated_by` left alone, the status overwritten.
 *
 * This job makes no outbound call, so no HTTP retry/backoff applies. It follows
 * the scheduling convention: registered in routes/console.php with
 * `withoutOverlapping()`, like every other job here.
 *
 * The cadence is `everyFiveMinutes()` rather than the `daily()` its siblings use,
 * because a 30-minute window measured on a daily tick is not a window at all.
 * v13 states no frequency; this is the implementation choice, not a requirement.
 */
class ResolveIssuedReturnWindows extends Command
{
    protected $signature = 'blood-units:resolve-issuance';

    protected $description = 'Resolve every blood unit whose issuance return window lapsed without a return';

    /** Same bound the distance-cache job uses. */
    private const MAX_ATTEMPTS = 4;

    private const BACKOFF_BASE_MS = 100;

    public function handle(IssuanceReturnWindow $window): int
    {
        $resolved = 0;
        $failed = 0;

        // chunkById, because resolving a unit removes it from this very query: an
        // offset-paged loop would skip the rows that slide into the gap.
        $window->lapsedQuery()
            ->chunkById(200, function ($units) use (&$resolved, &$failed): void {
                foreach ($units as $unit) {
                    // resolveOne() absorbs its own failures and reports exhaustion
                    // as false, so nothing throws past here and one bad unit cannot
                    // take the rest of the run down with it.
                    if ($this->resolveOne($unit)) {
                        $resolved++;

                        continue;
                    }

                    $failed++;
                }
            }, 'serial_number');

        $this->info("Resolved {$resolved} lapsed issuance window(s)".($failed > 0 ? ", {$failed} left for the next run" : '').'.');

        return Command::SUCCESS;
    }

    /**
     * @return bool whether the unit ended up resolved
     */
    private function resolveOne(BloodUnit $unit): bool
    {
        try {
            retry(
                times: self::MAX_ATTEMPTS,
                sleepMilliseconds: fn (int $attempt) => self::BACKOFF_BASE_MS * (2 ** ($attempt - 1)),
                when: fn (Throwable $e) => $this->report($e, $unit),
                callback: function () use ($unit): void {
                    // Re-read under a row lock: a correction recording a late return
                    // may have moved the unit to STORED since the query above ran,
                    // and that correction holds this same lock. The re-check is what
                    // makes the lock worth taking.
                    DB::transaction(function () use ($unit): void {
                        $fresh = BloodUnit::query()
                            ->whereKey($unit->getKey())
                            ->lockForUpdate()
                            ->first();

                        if ($fresh === null || $fresh->status !== BloodUnitStatus::Issued) {
                            return;
                        }

                        $fresh->update([
                            'status' => BloodUnitStatus::IssuedUnreturned,
                            'version' => $fresh->version + 1,
                        ]);
                    });
                },
            );
        } catch (Throwable $e) {
            $this->warn("Unit {$unit->serial_number} left for the next run: ".$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * `when` returning true is what makes retry() swallow and re-run; every
     * failure is worth a further attempt, so this only reports.
     */
    private function report(Throwable $e, BloodUnit $unit): bool
    {
        $this->warn("Unit {$unit->serial_number} attempt failed: ".$e->getMessage());

        return true;
    }
}
