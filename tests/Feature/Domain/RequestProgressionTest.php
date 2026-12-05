<?php

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnitTimeline;
use App\Services\BloodRequests\RequestProgression;
use App\Services\BloodUnits\BloodRequestStatusRecomputer;
use App\Support\Progression\Progression;
use App\Support\Progression\ProgressionState;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.1, R5.2 (R5.1 addition, drafted: docs/agent-generated/request-progression-paths.md) - the progression of the facility's own request:
| one line of five steps with a count each, over every slot that is not cancelled. A step is done only when all of them have reached
| it, the first step not done is current, and a later step with some progress stays upcoming.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Requesting Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'ADMINISTRATOR');
    $this->other = T::facility('Holding Blood Bank');
    $this->otherStaff = T::staff(T::user(T::profile('Holder', 'Blood')), $this->other, 'ADMINISTRATOR');
});

function rqLine(Progression $progression): array
{
    return array_map(fn ($step): string => $step->label.' '.match ($step->state) {
        ProgressionState::Done => '✓',
        ProgressionState::Current => '●',
        default => '○',
    }, $progression->steps);
}

function rqNote(Progression $progression, string $label): ?string
{
    return collect($progression->steps)->first(fn ($step): bool => $step->label === $label)?->note;
}

function rqOf(BloodRequest $request): Progression
{
    return app(RequestProgression::class)->for($request->fresh());
}

/** A slot of the request at a status, with a stored unit linked to it unless it is pending or cancelled. */
function rqSlot(object $test, BloodRequest $request, RequestUnitStatus $status, bool $crossmatched = false, bool $heldElsewhere = false): BloodRequestUnit
{
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', $status->value);

    if (in_array($status, [RequestUnitStatus::Pending, RequestUnitStatus::Cancelled], true)) {
        return $slot;
    }

    $holder = $heldElsewhere ? $test->other : $test->bank;
    $unit = T::screenedUnit($holder, $heldElsewhere ? $test->otherStaff : $test->staff, BloodUnitStatus::Stored, ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);

    if ($crossmatched) {
        BloodUnitTimeline::query()->create([
            'blood_id' => $unit->getKey(),
            'action' => BloodUnitAction::PassedCrossmatching,
            'recorded_by' => $unit->added_by,
            'bsf_verified_id_at_time' => $test->bank->getKey(),
            'description' => 'PASSED_CROSSMATCHING',
            'occured_at' => now()->subHour(),
            'patient_id' => $request->patient_id,
            'request_id' => $request->getKey(),
        ]);
    }

    return $slot;
}

function rqRequest(object $test, array $with = []): BloodRequest
{
    return T::request($test->bank, $test->staff, ...$with);
}

it('shows a request that has nothing yet as Assign units, with the steps after it upcoming (R5.1, R5.2)', function (): void {
    $request = rqRequest($this);
    foreach (range(1, 3) as $ignored) {
        rqSlot($this, $request, RequestUnitStatus::Pending);
    }

    $progression = rqOf($request);

    expect(rqLine($progression))->toBe(['Requested ✓', 'Assign units ●', 'Units on site ○', 'Crossmatch units ○', 'Issue units ○'])
        ->and(rqNote($progression, 'Requested'))->toContain('3 units asked')
        ->and(rqNote($progression, 'Assign units'))->toBe('3 of 3 slots still need a unit')
        ->and($progression->outcome)->toBeNull();
});

it('counts a mixed request over all its slots, the first step not complete current and a later one with progress staying upcoming (R5.1, R5.2)', function (): void {
    $request = rqRequest($this);
    rqSlot($this, $request, RequestUnitStatus::Issued);
    rqSlot($this, $request, RequestUnitStatus::OnSite, crossmatched: true);
    rqSlot($this, $request, RequestUnitStatus::Pending);

    $progression = rqOf($request);

    expect(rqLine($progression))->toBe(['Requested ✓', 'Assign units ●', 'Units on site ○', 'Crossmatch units ○', 'Issue units ○'])
        ->and(rqNote($progression, 'Assign units'))->toBe('1 of 3 slots still need a unit')
        ->and(rqNote($progression, 'Units on site'))->toBe('2 of 3 on site')
        // The issued slot has no passed result on file: the emergency skip, counted as past the step.
        ->and(rqNote($progression, 'Crossmatch units'))->toContain('2 of 3 crossmatched', '1 skipped (emergency)')
        ->and(rqNote($progression, 'Issue units'))->toBe('1 of 3 issued');
});

it('waits on the issue once every slot has its unit on site and crossmatched (R5.1, R5.2, R4.2.5)', function (): void {
    $request = rqRequest($this);
    rqSlot($this, $request, RequestUnitStatus::OnSite, crossmatched: true);
    rqSlot($this, $request, RequestUnitStatus::OnSite, crossmatched: true);

    expect(rqLine(rqOf($request)))->toBe(['Requested ✓', 'Units assigned ✓', 'Units on site ✓', 'Units crossmatched ✓', 'Issue units ●']);
});

it('counts a unit crossmatched for the patient before it was assigned and is still at another facility, leaving the arrival the step that waits (R4.2.5, R5.2)', function (): void {
    $request = rqRequest($this);
    rqSlot($this, $request, RequestUnitStatus::ReadyForPickup, crossmatched: true, heldElsewhere: true);

    $progression = rqOf($request);

    expect(rqLine($progression))->toBe(['Requested ✓', 'Units assigned ✓', 'Units on site ●', 'Units crossmatched ✓', 'Issue units ○'])
        ->and(rqNote($progression, 'Units on site'))->toBe('0 of 1 on site');
});

it('counts only the slots that are not cancelled, and says how many were (R5.1)', function (): void {
    $request = rqRequest($this);
    rqSlot($this, $request, RequestUnitStatus::OnSite, crossmatched: true);
    rqSlot($this, $request, RequestUnitStatus::OnSite, crossmatched: true);
    rqSlot($this, $request, RequestUnitStatus::Cancelled);

    $progression = rqOf($request);

    expect(rqLine($progression))->toBe(['Requested ✓', 'Units assigned ✓', 'Units on site ✓', 'Units crossmatched ✓', 'Issue units ●'])
        ->and(rqNote($progression, 'Requested'))->toContain('3 units asked', '1 cancelled')
        ->and(rqNote($progression, 'Issue units'))->toBe('0 of 2 issued');
});

it('ends a request whose slots were all issued at Done (R5.1)', function (): void {
    $request = rqRequest($this);
    rqSlot($this, $request, RequestUnitStatus::Issued, crossmatched: true);
    rqSlot($this, $request, RequestUnitStatus::Issued, crossmatched: true);
    app(BloodRequestStatusRecomputer::class)->recompute($request->fresh());

    $progression = rqOf($request);

    expect(rqLine($progression))->toBe(['Requested ✓', 'Units assigned ✓', 'Units on site ✓', 'Units crossmatched ✓', 'Units issued ✓'])
        ->and($progression->outcome['label'])->toBe('Done');
});

it('ends a request cancelled after some slots were issued at Cancelled, which is what R5.1 says it reads as (R5.1)', function (): void {
    $request = rqRequest($this);
    rqSlot($this, $request, RequestUnitStatus::Issued, crossmatched: true);
    rqSlot($this, $request, RequestUnitStatus::Cancelled);
    rqSlot($this, $request, RequestUnitStatus::Cancelled);
    app(BloodRequestStatusRecomputer::class)->recompute($request->fresh());

    $progression = rqOf($request);

    expect(rqLine($progression))->toBe(['Requested ✓', 'Units assigned ✓', 'Units on site ✓', 'Units crossmatched ✓', 'Units issued ✓', 'Cancelled ✓'])
        ->and(rqNote($progression, 'Cancelled'))->toContain('1 of 3 issued, 2 cancelled')
        ->and($progression->outcome['label'])->toBe('Cancelled');
});

it('ends a request cancelled before anything was issued at Cancelled, with only the steps that happened (R5.1)', function (): void {
    $request = rqRequest($this);
    rqSlot($this, $request, RequestUnitStatus::Cancelled);
    rqSlot($this, $request, RequestUnitStatus::Cancelled);
    app(BloodRequestStatusRecomputer::class)->recompute($request->fresh());

    $progression = rqOf($request);

    expect(rqLine($progression))->toBe(['Requested ✓', 'Cancelled ✓'])
        ->and(rqNote($progression, 'Cancelled'))->toContain('2 slots cancelled')
        ->and($progression->outcome['label'])->toBe('Cancelled');
});

it('shows a request for an unverified facility\'s patient with no stay on site, crossmatch or issue, ending as having left the system (R5.2)', function (): void {
    $request = rqRequest($this, ['forUnverifiedFacility' => T::unverifiedFacility()]);
    rqSlot($this, $request, RequestUnitStatus::ReadyForPickup);
    rqSlot($this, $request, RequestUnitStatus::ReadyForPickup);

    expect(rqLine(rqOf($request)))->toBe(['Requested ✓', 'Units assigned ✓', 'Units handed to courier ●']);

    BloodRequestUnit::query()->where('blood_request_id', $request->getKey())->update(['status' => RequestUnitStatus::TransferredOutOfSys->value]);
    app(BloodRequestStatusRecomputer::class)->recompute($request->fresh());

    $progression = rqOf($request);

    expect(rqLine($progression))->toBe(['Requested ✓', 'Units assigned ✓', 'Units handed to courier ✓'])
        ->and($progression->outcome['label'])->toBe('Left the system');
});
