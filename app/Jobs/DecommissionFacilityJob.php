<?php

namespace App\Jobs;

use App\Enums\FacilityDecommissionStatus;
use App\Models\FacilityDecommission;
use App\Services\Facilities\DecommissionNotices;
use App\Services\Facilities\FacilityDecommissioner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * R3.1: the background half of a decommission. Decommissions run one at a time: the next waits in the queue behind a
 * shared lock instead of running beside the first. Each retry (and Resume) carries on from what is left, and when the
 * attempts are used up the run is marked Stopped with the reason.
 */
class DecommissionFacilityJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** The shared lock's name: one decommission at a time, across facilities. */
    public const LOCK = 'facility-decommission';

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $timeout = 3600;

    public function __construct(public readonly int $runId)
    {
        $this->afterCommit = true;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        // Waits (is released back to the queue) while another decommission holds the lock; the lock expires on its own
        // if a worker dies.
        return [(new WithoutOverlapping(self::LOCK))->releaseAfter(30)->expireAfter(3900)];
    }

    public function handle(FacilityDecommissioner $decommissioner): void
    {
        $run = FacilityDecommission::query()->find($this->runId);

        if ($run === null || $run->status === FacilityDecommissionStatus::Completed) {
            return;
        }

        $decommissioner->run($run);
    }

    public function failed(Throwable $exception): void
    {
        $stopped = FacilityDecommission::query()
            ->whereKey($this->runId)
            ->where('status', '!=', FacilityDecommissionStatus::Completed->value)
            ->update([
                'status' => FacilityDecommissionStatus::Failed->value,
                'last_error' => mb_substr($exception->getMessage(), 0, 2000),
            ]);

        if ($stopped > 0) {
            app(DecommissionNotices::class)->stopped(FacilityDecommission::query()->findOrFail($this->runId));
        }
    }
}
