<?php

use App\Enums\FacilityDecommissionStatus;
use App\Jobs\DecommissionFacilityJob;
use App\Models\FacilityDecommission;
use App\Models\User;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R3.1: a facility has at most one decommission that is not finished, whether it is running or stopped and waiting to
| be resumed, so a second request, from a double click or a second admin, cannot start beside it. Once it is completed
| (the facility reinstated and later decommissioned again) a new run is allowed.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->facility = T::facility('Closing Bank');
    $this->admin = User::factory()->withAppAdmin()->create()->appAdminAccount;
});

function startRun(object $test, object $facility, FacilityDecommissionStatus $status = FacilityDecommissionStatus::Running): FacilityDecommission
{
    return FacilityDecommission::query()->create([
        'bsf_verified_id' => $facility->getKey(),
        'started_by' => $test->admin->getKey(),
        'status' => $status,
    ]);
}

it('allows one unfinished decommission per facility, running or stopped (R3.1)', function (FacilityDecommissionStatus $status): void {
    $run = startRun($this, $this->facility, $status);

    expect(FacilityDecommission::unfinishedFor($this->facility)?->getKey())->toBe($run->getKey())
        ->and(fn () => startRun($this, $this->facility))->toThrow(UniqueConstraintViolationException::class);
})->with([FacilityDecommissionStatus::Running, FacilityDecommissionStatus::Failed]);

it('allows a new decommission once the earlier one is completed, and another facility\'s alongside (R3.1)', function (): void {
    $first = startRun($this, $this->facility);
    $first->update(['status' => FacilityDecommissionStatus::Completed, 'finished_at' => now()]);

    expect(FacilityDecommission::unfinishedFor($this->facility))->toBeNull();

    $again = startRun($this, $this->facility);
    $other = startRun($this, T::facility('Other Bank'));

    expect($again->status)->toBe(FacilityDecommissionStatus::Running)
        ->and($other->status)->toBe(FacilityDecommissionStatus::Running);
});

it('makes a second facility\'s decommission wait while the first runs, then lets it through (R3.1)', function (): void {
    $first = new DecommissionFacilityJob(startRun($this, $this->facility)->getKey());
    $second = new DecommissionFacilityJob(startRun($this, T::facility('Other Bank'))->getKey());

    $queued = Mockery::mock(QueueJob::class);
    $queued->shouldReceive('release')->once()->with(30);
    $second->setJob($queued);

    $ran = [];

    // While the first holds the lock the second is put back on the queue, not run beside it.
    $first->middleware()[0]->handle($first, function () use ($second, &$ran): void {
        $ran[] = 'first';

        $second->middleware()[0]->handle($second, function () use (&$ran): void {
            $ran[] = 'second, too early';
        });
    });

    expect($ran)->toBe(['first']);

    // Once the first is done the lock is free and the second goes through.
    $second->middleware()[0]->handle($second, function () use (&$ran): void {
        $ran[] = 'second';
    });

    expect($ran)->toBe(['first', 'second']);
});
