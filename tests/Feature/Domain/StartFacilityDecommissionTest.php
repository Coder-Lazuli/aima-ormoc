<?php

use App\Actions\StartFacilityDecommissionAction;
use App\Enums\BsfStatus;
use App\Enums\FacilityDecommissionStatus;
use App\Jobs\DecommissionFacilityJob;
use App\Models\Audit;
use App\Models\FacilityDecommission;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R3.1: starting a decommission. In one short step the facility stops being offered anywhere, the run is recorded and the
| rest is queued; a wrong name, a facility already decommissioned and a run already under way are all refused.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    Queue::fake([DecommissionFacilityJob::class]);

    $this->facility = T::facility('Closing Bank');
    // The facility row stamps who changed it, so the admin is signed in as in the panel.
    $user = User::factory()->withAppAdmin()->create();
    $this->actingAs($user);
    $this->admin = $user->appAdminAccount;
});

it('flips the status, records the run with what was in flight, audits it and queues the rest (R3.1)', function (): void {
    T::staff(T::user(T::profile('Closing', 'Admin')), $this->facility, 'ADMINISTRATOR');
    T::request($this->facility, T::staff(T::user(T::profile('Closing', 'Clerk')), $this->facility));

    $run = app(StartFacilityDecommissionAction::class)->handle($this->facility, $this->admin, '  closing bank ');

    expect($this->facility->fresh()->status)->toBe(BsfStatus::Decommissioned)
        ->and($run->status)->toBe(FacilityDecommissionStatus::Running)
        ->and($run->started_by)->toBe($this->admin->getKey())
        ->and($run->totals['in_flight_when_started']['requests'])->toBe(1);

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_DECOMMISSIONED'))->sole();

    expect($audit->details['from_status'])->toBe('ACTIVE')
        ->and($audit->details['in_flight']['requests'])->toBe(1);

    Queue::assertPushed(DecommissionFacilityJob::class, fn (DecommissionFacilityJob $job): bool => $job->runId === $run->getKey());
});

it('can decommission a suspended facility too (R3.1)', function (): void {
    $this->facility->update(['status' => BsfStatus::Suspended]);

    app(StartFacilityDecommissionAction::class)->handle($this->facility->fresh(), $this->admin, 'Closing Bank');

    expect($this->facility->fresh()->status)->toBe(BsfStatus::Decommissioned);
});

it('refuses a wrong name and changes nothing (R3.1)', function (): void {
    expect(fn () => app(StartFacilityDecommissionAction::class)->handle($this->facility, $this->admin, 'Closing'))
        ->toThrow(ValidationException::class);

    expect($this->facility->fresh()->status)->toBe(BsfStatus::Active)
        ->and(FacilityDecommission::query()->count())->toBe(0);

    Queue::assertNothingPushed();
});

it('refuses a facility already decommissioned or already being decommissioned, so a second request starts nothing (R3.1)', function (): void {
    app(StartFacilityDecommissionAction::class)->handle($this->facility, $this->admin, 'Closing Bank');

    // The double click: the facility is already decommissioned.
    expect(fn () => app(StartFacilityDecommissionAction::class)->handle($this->facility->fresh(), $this->admin, 'Closing Bank'))
        ->toThrow(ValidationException::class, 'already decommissioned');

    // A reinstated facility whose earlier run has not finished cannot be started again either.
    $this->facility->fresh()->update(['status' => BsfStatus::Active]);

    expect(fn () => app(StartFacilityDecommissionAction::class)->handle($this->facility->fresh(), $this->admin, 'Closing Bank'))
        ->toThrow(ValidationException::class, 'already under way');

    expect(FacilityDecommission::query()->count())->toBe(1);
    Queue::assertPushed(DecommissionFacilityJob::class, 1);
});
