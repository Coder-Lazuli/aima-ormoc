<?php

use App\Actions\AliquotUnitAction;
use App\Actions\DiscardBloodUnitAction;
use App\Actions\ProcessComponentAction;
use App\Actions\RecordScreeningResultAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2 — the blood unit lifecycle end to end.
|
| A whole-blood unit collected into PROCESSING, processed into components, the
| shared donation screening result applied across the family, the survivors
| held for discard and confirmed disposed. This is the walk the individual
| action tests deliberately do not make: the point is that the transitions
| compose, and that the write-once root id keeps the family resolvable through
| every step.
|
| The per-requirement refusals live in the individual files; this file is only
| concerned with the path that is supposed to work.
*/

beforeEach(function (): void {
    T::seedReferenceData();
});

it('walks a collected donation from processing to confirmed disposal', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    $root = T::unit($bank, $staff, BloodUnitStatus::Processing, [
        'max_approx_volume_ml' => 500,
        'current_approx_volume_ml' => 500,
    ]);

    // R4.2.2: a whole-blood unit may yield several components.
    $children = app(ProcessComponentAction::class)->handle($root, ['components' => [
        ['component' => 'PACKED_RBC', 'volume_ml' => 250, 'min_temp_c' => 1, 'max_temp_c' => 6, 'additive_solution' => 'SAGM'],
        ['component' => 'PLATELETS', 'volume_ml' => 60, 'min_temp_c' => 20, 'max_temp_c' => 24],
    ]], $staff);

    expect($root->refresh()->status)->toBe(BloodUnitStatus::ProcessedToComponent)
        ->and($children)->toHaveCount(2)
        ->and($children->map(fn (BloodUnit $c): BloodUnitStatus => $c->fresh()->status)->unique()->values()->all())->toBe([BloodUnitStatus::Quarantined]);

    // R4.2.4: one pilot-tube test, applied to every unit sharing the root id, so the components are
    // released together (the whole-blood root takes the traceability entry).
    $applied = app(RecordScreeningResultAction::class)->handle($children->first(), ['result' => 'PASSED'], $staff);

    expect($applied)->toHaveCount(3)
        ->and($children->map(fn (BloodUnit $c): BloodUnitStatus => $c->fresh()->status)->all())->toBe([BloodUnitStatus::Stored, BloodUnitStatus::Stored]);

    // R4.2.3: a stored component may itself be split, and the aliquot still traces
    // back to the original whole-blood unit rather than to its component parent.
    $aliquot = app(AliquotUnitAction::class)->handle($children->first()->fresh(), [
        'volume_ml' => 50,
    ], $staff);

    expect($aliquot->root_id)->toBe($root->root_id)
        ->and($aliquot->parent_id)->toBe($children->first()->serial_number)
        ->and($aliquot->expiration->toDateTimeString())
        ->toBe($children->first()->expiration->toDateTimeString());

    // The aliquot of a released unit is released too.
    expect($aliquot->refresh()->status)->toBe(BloodUnitStatus::Stored);

    // R4.2.8: expiry reaches every non-terminal status, then staff confirm
    // the physical disposal that TO_DISCARD only concludes.
    $children->each(fn (BloodUnit $child) => $child->update(['expiration' => now()->subDay()]));
    $aliquot->update(['expiration' => now()->subDay()]);

    $this->artisan('blood-units:expire')->assertSuccessful();

    expect(BloodUnit::query()->where('status', BloodUnitStatus::ToDiscard)->count())->toBe(3);

    foreach ($children as $child) {
        app(DiscardBloodUnitAction::class)->handle($child->fresh(), $staff);
    }

    expect($children->map(fn (BloodUnit $c): BloodUnitStatus => $c->refresh()->status)->all())
        ->toBe([BloodUnitStatus::Discarded, BloodUnitStatus::Discarded]);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('keeps the family resolvable by the write-once root id after a transfer', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $destination = T::facility('Other Blood Bank');

    $root = T::unit($bank, $staff, BloodUnitStatus::Processing);
    $child = app(ProcessComponentAction::class)->handle($root, ['components' => [[
        'component' => 'PACKED_RBC',
        'volume_ml' => 250,
        'min_temp_c' => 1,
        'max_temp_c' => 6,
        'additive_solution' => 'SAGM',
    ]]], $staff)->first();

    app(RecordScreeningResultAction::class)->handle($child, ['result' => 'PASSED'], $staff);

    T::putInBatch($child->refresh(), $destination->bsf_id, $staff);
    $inTransit = app(TransferBloodUnitAction::class)->dispatch($child->fresh(), $staff);

    // root_id is never rewritten, so the family is still one query away.
    expect($inTransit->root_id)->toBe($root->root_id)
        ->and(BloodUnit::query()->where('root_id', $root->root_id)->count())->toBe(2)
        ->and(BloodUnit::query()->where('root_id', $root->root_id)->pluck('parent_id')->filter()->count())->toBe(1);
});
