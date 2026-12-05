<?php

use App\Actions\DispatchBatchAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BloodUnitTimeline;
use App\Services\BloodUnits\UnitProgression;
use App\Support\Progression\Progression;
use App\Support\Progression\ProgressionState;
use Illuminate\Support\Carbon;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.11 (drafted, docs/agent-generated/unit-progression-paths.md) - the progression of a blood unit: a head by how it came to be,
| then what it is doing now. Not done is a verb and done is past tense; a step is current only when something waits on the
| facility; a unit that expired or failed screening keeps only the steps that happened and ends in Discard.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Holding Bank');
    $this->staff = T::staff(T::user(T::profile('Holder')), $this->bank, 'ADMINISTRATOR');
    $this->other = T::facility('Destination Bank');
    T::staff(T::user(T::profile('Receiver')), $this->other, 'ADMINISTRATOR');
});

/** A step as one line: its name and where it stands (✓ done, ● current, ○ upcoming). */
function progLine(Progression $progression): array
{
    return array_map(fn ($step): string => $step->label.' '.match ($step->state) {
        ProgressionState::Done => '✓',
        ProgressionState::Current => '●',
        default => '○',
    }, $progression->steps);
}

function progNote(Progression $progression, string $label): ?string
{
    return collect($progression->steps)->first(fn ($step): bool => $step->label === $label)?->note;
}

function progOf(object $test, BloodUnit $unit): Progression
{
    return app(UnitProgression::class)->for($unit->fresh(), (int) $test->bank->getKey());
}

/** An entry of the unit's history, written for the facility that holds it unless another is given. */
function progEntry(BloodUnit $unit, BloodUnitAction $action, int $hoursAgo, ?int $facility = null, array $with = []): BloodUnitTimeline
{
    return BloodUnitTimeline::query()->create([
        'blood_id' => $unit->getKey(),
        'action' => $action,
        'recorded_by' => $unit->added_by,
        'bsf_verified_id_at_time' => $facility ?? $unit->kept_by_verified_bsf,
        'description' => $action->value,
        'occured_at' => Carbon::now()->subHours($hoursAgo),
        ...$with,
    ]);
}

const PROG_DEFAULT = ['Reserve for patient ○', 'Crossmatch ○', 'Issue ○'];

/** A unit of the facility in the state a case names, with the entries that got it there. */
function progScenario(object $test, string $case): BloodUnit
{
    $make = fn (BloodUnitStatus $status, array $with = [], string $component = 'WHOLE_BLOOD'): BloodUnit => T::screenedUnit($test->bank, $test->staff, $status, $with, $component);

    return match ($case) {
        'whole blood waiting for the result' => tap($make(BloodUnitStatus::Quarantined), fn (BloodUnit $u) => progEntry($u, BloodUnitAction::Collected, 5)),
        'whole blood screened and free' => tap($make(BloodUnitStatus::Stored), function (BloodUnit $u): void {
            progEntry($u, BloodUnitAction::Collected, 5);
            progEntry($u, BloodUnitAction::PassedScreening, 3);
        }),
        'component waiting for the result' => tap($make(BloodUnitStatus::Quarantined, [], 'PLATELETS'), fn (BloodUnit $u) => progEntry($u, BloodUnitAction::ProcessedFromWholeBlood, 4)),
        'aliquot' => tap($make(BloodUnitStatus::Stored), fn (BloodUnit $u) => progEntry($u, BloodUnitAction::AliquotedFromParent, 2)),
        'external unit' => tap($make(BloodUnitStatus::Stored), fn (BloodUnit $u) => progEntry($u, BloodUnitAction::Added, 2)),
        'received unit' => tap($make(BloodUnitStatus::Stored), fn (BloodUnit $u) => progEntry($u, BloodUnitAction::Stored, 2)),
        'whole blood being processed' => tap($make(BloodUnitStatus::Processing), fn (BloodUnit $u) => progEntry($u, BloodUnitAction::Collected, 1)),
    };
}

it('shows how a unit came to be as one done step, then the steps ahead, and no current step for a free stored unit (R4.2.11)', function (string $case, array $line): void {
    expect(progLine(progOf($this, progScenario($this, $case))))->toBe($line);
})->with([
    'whole blood waiting for the result' => ['whole blood waiting for the result', ['Collected ✓', 'Screen unit ●', ...PROG_DEFAULT]],
    'whole blood screened and free' => ['whole blood screened and free', ['Collected ✓', 'Screened ✓', ...PROG_DEFAULT]],
    'component waiting for the result' => ['component waiting for the result', ['Processed ✓', 'Screen unit ●', ...PROG_DEFAULT]],
    'aliquot' => ['aliquot', ['Split ✓', ...PROG_DEFAULT]],
    'external unit' => ['external unit', ['Added ✓', ...PROG_DEFAULT]],
    'received unit' => ['received unit', ['Received ✓', ...PROG_DEFAULT]],
    'whole blood being processed' => ['whole blood being processed', ['Collected ✓', 'Process ●']],
]);

it('ends a processed whole-blood unit at Processed, with how many components it made (R4.2.2, R4.2.11)', function (): void {
    $root = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::ProcessedToComponent);
    progEntry($root, BloodUnitAction::Collected, 6);
    progEntry($root, BloodUnitAction::ProcessedToComponent, 5);
    T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored, ['parent_id' => $root->getKey(), 'root_id' => $root->getKey()], 'PLATELETS');
    T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored, ['parent_id' => $root->getKey(), 'root_id' => $root->getKey()], 'PACKED_RBC');

    $progression = progOf($this, $root);

    expect(progLine($progression))->toBe(['Collected ✓', 'Processed ✓'])
        ->and(progNote($progression, 'Processed'))->toContain('Made 2 components')
        ->and($progression->outcome['label'])->toBe('Processed');
});

it('puts the reservation made at collection before the screening result (R4.2.1, R4.2.11)', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request);
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Quarantined, ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);
    progEntry($unit, BloodUnitAction::Collected, 5);
    progEntry($unit, BloodUnitAction::Reserved, 5, with: ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);

    expect(progLine(progOf($this, $unit)))->toBe(['Collected ✓', 'Reserved for patient ✓', 'Screen unit ●', 'Crossmatch ○', 'Issue ○']);
});

it('waits on the crossmatch for a unit reserved for a patient of the facility, then on the issue once it is compatible (R4.2.5, R4.2.11)', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request);
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored, ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);
    progEntry($unit, BloodUnitAction::Collected, 6);
    progEntry($unit, BloodUnitAction::PassedScreening, 5);
    progEntry($unit, BloodUnitAction::Reserved, 4, with: ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);

    expect(progLine(progOf($this, $unit)))->toBe(['Collected ✓', 'Screened ✓', 'Reserved for patient ✓', 'Crossmatch ●', 'Issue ○']);

    progEntry($unit, BloodUnitAction::PassedCrossmatching, 3, with: ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey(), 'patient_id' => $request->patient_id]);

    expect(progLine(progOf($this, $unit)))->toBe(['Collected ✓', 'Screened ✓', 'Reserved for patient ✓', 'Crossmatched ✓', 'Issue ●']);
});

it('ends an issued unit at Issued, and reads an issue with no compatible crossmatch on file as the emergency skip (R4.2.6, R4.2.11)', function (bool $crossmatched, string $step): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request);
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Issued, ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);
    progEntry($unit, BloodUnitAction::Collected, 6);
    progEntry($unit, BloodUnitAction::PassedScreening, 5);
    progEntry($unit, BloodUnitAction::Reserved, 4, with: ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);

    if ($crossmatched) {
        progEntry($unit, BloodUnitAction::PassedCrossmatching, 3, with: ['request_id' => $request->getKey(), 'patient_id' => $request->patient_id]);
    }

    progEntry($unit, BloodUnitAction::Issued, 1);

    $progression = progOf($this, $unit);

    expect(progLine($progression))->toBe(['Collected ✓', 'Screened ✓', 'Reserved for patient ✓', $step.' ✓', 'Issued ✓'])
        ->and($progression->outcome['label'])->toBe('Issued');
})->with([
    'crossmatched' => [true, 'Crossmatched'],
    'emergency skip' => [false, 'Crossmatch skipped'],
]);

it('reopens the line for an issued unit that came back: it is in stock and linked again (R4.2.6, R4.2.11)', function (): void {
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request);
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored, ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);
    progEntry($unit, BloodUnitAction::Collected, 6);
    progEntry($unit, BloodUnitAction::PassedScreening, 5);
    progEntry($unit, BloodUnitAction::Reserved, 4, with: ['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);
    progEntry($unit, BloodUnitAction::PassedCrossmatching, 3, with: ['request_id' => $request->getKey(), 'patient_id' => $request->patient_id]);
    progEntry($unit, BloodUnitAction::Issued, 2);
    progEntry($unit, BloodUnitAction::ReturnedUnopened, 1);

    $progression = progOf($this, $unit);

    expect(progLine($progression))->toBe(['Collected ✓', 'Screened ✓', 'Reserved for patient ✓', 'Crossmatched ✓', 'Issue ●'])
        ->and($progression->outcome)->toBeNull();
});

it('walks a unit set aside for another facility from the batch to the courier to receipt, drawn from the real entries (R4.2.7, R4.2.10, R4.2.11)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored);
    progEntry($unit, BloodUnitAction::Collected, 6);
    progEntry($unit, BloodUnitAction::PassedScreening, 5);

    T::setAside($unit, $this->other, $this->staff);

    $progression = progOf($this, $unit);

    expect(progLine($progression))->toBe(['Collected ✓', 'Screened ✓', 'Set aside for facility ✓', 'Hand to courier ●', 'Received ○'])
        ->and(progNote($progression, 'Set aside for facility'))->toContain($this->other->full_name)
        ->and(progNote($progression, 'Received'))->toBe('Waiting for '.$this->other->full_name);

    $batch = BloodBatch::query()->sole();
    app(DispatchBatchAction::class)->handle($batch, $this->staff, (int) $batch->version);

    expect(progLine(progOf($this, $unit)))->toBe(['Collected ✓', 'Screened ✓', 'Set aside for facility ✓', 'Handed to courier ✓', 'Received ●']);
});

it('ends a unit sent to an unverified facility at the courier, as having left the system (R4.2.7, R4.2.11)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::TransferredOutOfSystem);
    progEntry($unit, BloodUnitAction::Collected, 6);
    progEntry($unit, BloodUnitAction::PassedScreening, 5);
    progEntry($unit, BloodUnitAction::Transferred, 1);

    $progression = progOf($this, $unit);

    expect(progLine($progression))->toBe(['Collected ✓', 'Screened ✓', 'Handed to courier ✓'])
        ->and(progNote($progression, 'Handed to courier'))->toContain('Left the system')
        ->and($progression->outcome['label'])->toBe('Left the system');
});

it('dates a reservation by the last one since the reservation was last cleared (R4.2.7, R4.2.11)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $request = T::request($this->bank, $this->staff);
    $slot = T::requestUnit($request);
    $unit->update(['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);
    progEntry($unit, BloodUnitAction::PassedScreening, 9);
    progEntry($unit, BloodUnitAction::Reserved, 8);
    progEntry($unit, BloodUnitAction::ReservationCleared, 7);
    progEntry($unit, BloodUnitAction::Reserved, 2);

    expect(progNote(progOf($this, $unit), 'Reserved for patient'))->toBe(Carbon::now()->subHours(2)->format('M j, Y g:i A'));
});

it('keeps only the steps that happened for a unit that expired or failed screening, and ends in Discard, then Discarded once confirmed (R4.2.4, R4.2.8, R4.2.11)', function (string $case, array $line, ?string $outcome): void {
    $unit = match ($case) {
        'stored unit expired' => tap(T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::ToDiscard), function (BloodUnit $u): void {
            progEntry($u, BloodUnitAction::Collected, 9);
            progEntry($u, BloodUnitAction::PassedScreening, 8);
            progEntry($u, BloodUnitAction::Expired, 1);
        }),
        'stored unit expired and disposal confirmed' => tap(T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Discarded), function (BloodUnit $u): void {
            progEntry($u, BloodUnitAction::Collected, 9);
            progEntry($u, BloodUnitAction::PassedScreening, 8);
            progEntry($u, BloodUnitAction::Expired, 2);
            progEntry($u, BloodUnitAction::Discarded, 1, with: ['notes' => 'Bag destroyed']);
        }),
        'quarantined whole blood expired with no result' => tap(T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::ToDiscard), function (BloodUnit $u): void {
            progEntry($u, BloodUnitAction::Collected, 9);
            progEntry($u, BloodUnitAction::Expired, 1);
        }),
        'failed screening' => tap(T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::ToDiscard), function (BloodUnit $u): void {
            progEntry($u, BloodUnitAction::Collected, 9);
            progEntry($u, BloodUnitAction::FailedScreening, 1);
        }),
        'discarded by staff before expiry' => tap(T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Discarded), function (BloodUnit $u): void {
            progEntry($u, BloodUnitAction::Collected, 9);
            progEntry($u, BloodUnitAction::PassedScreening, 8);
            progEntry($u, BloodUnitAction::Discarded, 1, with: ['notes' => 'Bag leaked']);
        }),
    };

    $progression = progOf($this, $unit);

    expect(progLine($progression))->toBe($line)
        ->and($progression->outcome['label'] ?? null)->toBe($outcome);
})->with([
    'stored unit expired' => ['stored unit expired', ['Collected ✓', 'Screened ✓', 'Expired ✓', 'Discard ●'], null],
    'disposal confirmed' => ['stored unit expired and disposal confirmed', ['Collected ✓', 'Screened ✓', 'Expired ✓', 'Discarded ✓'], 'Discarded'],
    'no result' => ['quarantined whole blood expired with no result', ['Collected ✓', 'Expired ✓', 'Discard ●'], null],
    'failed screening' => ['failed screening', ['Collected ✓', 'Screened ✓', 'Discard ●'], null],
    'staff discard' => ['discarded by staff before expiry', ['Collected ✓', 'Screened ✓', 'Discarded ✓'], 'Discarded'],
]);

it('says why a unit is discarded, and never names a screening marker (R4.2.4, R4.2.8, R4.2.11)', function (): void {
    $failed = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::ToDiscard, ['hiv_ag_ab' => true]);
    progEntry($failed, BloodUnitAction::Collected, 9);
    progEntry($failed, BloodUnitAction::FailedScreening, 1);

    $noResult = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::ToDiscard);
    progEntry($noResult, BloodUnitAction::Collected, 9);
    progEntry($noResult, BloodUnitAction::Expired, 1);

    $shown = fn (BloodUnit $unit): string => collect(progOf($this, $unit)->steps)->map(fn ($step): string => $step->label.' '.$step->note)->implode(' ');

    expect(progNote(progOf($this, $failed), 'Screened'))->toStartWith('Failed')
        ->and($shown($failed))->not->toContain('HIV')->not->toContain('reactive')
        ->and(progNote(progOf($this, $noResult), 'Expired'))->toContain('no screening result');
});

it('draws only from this facility\'s own custody and leaves a voided entry out (R7.4, R4.2.11)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff, BloodUnitStatus::Stored);
    // What happened at the facility it came from is not this facility's to see: its history starts at receipt.
    progEntry($unit, BloodUnitAction::Collected, 9, (int) $this->other->getKey());
    progEntry($unit, BloodUnitAction::PassedScreening, 8, (int) $this->other->getKey());
    progEntry($unit, BloodUnitAction::Stored, 2);
    progEntry($unit, BloodUnitAction::Issued, 1, with: ['voided_at' => now()]);

    expect(progLine(progOf($this, $unit)))->toBe(['Received ✓', ...PROG_DEFAULT]);
});
