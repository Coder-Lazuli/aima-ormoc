<?php

use App\Actions\AliquotUnitAction;
use App\Actions\ProcessComponentAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DerivationType;
use App\Models\BloodUnit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.3 — aliquoting.
|
| The counterpart to component processing, and deliberately different in the
| one field that matters clinically: an aliquot inherits the parent's
| expiration unchanged, because closed-system aliquoting does not compromise
| sterility or shelf life.
|
| Closure over the module so each file does not redefine the same fixture.
*/

function aliquotFixture(BloodUnitStatus $status = BloodUnitStatus::Stored): array
{
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    return [$bank, $staff, T::unit($bank, $staff, $status)];
}

beforeEach(function (): void {
    T::seedReferenceData();
});

it('splits a stored unit into a smaller child that inherits the expiration', function (): void {
    [$bank, $staff, $unit] = aliquotFixture();

    $aliquot = app(AliquotUnitAction::class)->handle($unit, [
        'volume_ml' => 100,
    ], $staff);

    expect($aliquot->serial_number)->not->toBe($unit->serial_number)
        // R4.2.3: expiration is inherited unchanged, unlike a component.
        ->and($aliquot->expiration->toDateTimeString())->toBe($unit->expiration->toDateTimeString())
        ->and($aliquot->component)->toBe($unit->component)
        ->and($aliquot->derivation_type)->toBe(DerivationType::Aliquot)
        ->and($aliquot->parent_id)->toBe($unit->serial_number)
        // root_id is inherited, never recalculated, so the child still traces
        // back to the original whole-blood unit.
        ->and($aliquot->root_id)->toBe($unit->root_id)
        ->and($aliquot->status)->toBe(BloodUnitStatus::Stored);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('records the split on both sides and leaves the parent non-terminal', function (): void {
    [$bank, $staff, $unit] = aliquotFixture();

    $aliquot = app(AliquotUnitAction::class)->handle($unit, [
        'volume_ml' => 100,
    ], $staff);

    $unit->refresh();

    expect($unit->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->timeline()->pluck('action')->all())->toContain(BloodUnitAction::Aliquoted)
        ->and($aliquot->timeline()->pluck('action')->all())->toBe([BloodUnitAction::AliquotedFromParent]);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('inherits root_id from the parent being aliquoted, not from the immediate parent', function (): void {
    [$bank, $staff, $unit] = aliquotFixture(BloodUnitStatus::Processing);

    // whole blood -> component (R4.2.2) -> aliquot of that component.
    $component = app(ProcessComponentAction::class)->handle($unit, [
        'components' => [[
            'component' => 'PACKED_RBC',
            'volume_ml' => 250,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'additive_solution' => 'SAGM',
        ]],
    ], $staff)->first();

    // The component is released with its donation's screening result before it can be split.
    $component->update(['status' => BloodUnitStatus::Stored]);

    $aliquot = app(AliquotUnitAction::class)->handle($component->fresh(), [
        'volume_ml' => 100,
    ], $staff);

    // The aliquot's parent is the component, but its root is still the original
    // whole-blood unit - never the component it was taken from.
    expect($aliquot->parent_id)->toBe($component->serial_number)
        ->and($aliquot->root_id)->toBe($unit->serial_number)
        ->and($aliquot->root_id)->not->toBe($component->serial_number)
        // A component has its own shelf life, so the aliquot of one keeps the
        // component's expiration rather than the whole-blood unit's.
        ->and($aliquot->expiration->toDateTimeString())->toBe($component->expiration->toDateTimeString());
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses an aliquot that is not smaller than the unit it splits', function (): void {
    [$bank, $staff, $unit] = aliquotFixture();

    expect(fn () => app(AliquotUnitAction::class)->handle($unit, [
        'volume_ml' => 500,
    ], $staff))->toThrow(ValidationException::class);

    expect(BloodUnit::count())->toBe(1);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses to split an aliquot again', function (): void {
    [$bank, $staff, $unit] = aliquotFixture();

    $aliquot = app(AliquotUnitAction::class)->handle($unit, [
        'volume_ml' => 100,
    ], $staff);

    expect(fn () => app(AliquotUnitAction::class)->handle($aliquot, [
        'volume_ml' => 50,
    ], $staff))->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses to split a unit that is still being processed', function (): void {
    [$bank, $staff, $unit] = aliquotFixture(BloodUnitStatus::Processing);

    expect(fn () => app(AliquotUnitAction::class)->handle($unit, [
        'volume_ml' => 100,
    ], $staff))->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses to split a unit awaiting discard', function (): void {
    [$bank, $staff, $unit] = aliquotFixture(BloodUnitStatus::ToDiscard);

    expect(fn () => app(AliquotUnitAction::class)->handle($unit, [
        'volume_ml' => 100,
    ], $staff))->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses a split by staff at a different facility than the custodian', function (): void {
    [$bank, $staff, $unit] = aliquotFixture();

    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank);

    expect(fn () => app(AliquotUnitAction::class)->handle($unit, [
        'volume_ml' => 100,
    ], $outsider))->toThrow(AuthorizationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses a split against a stale version', function (): void {
    [$bank, $staff, $unit] = aliquotFixture();

    expect(fn () => app(AliquotUnitAction::class)->handle($unit, [
        'volume_ml' => 100,
    ], $staff, baseVersion: $unit->version + 5))->toThrow(ValidationException::class);
});

it('draws the aliquot volume off the parent (R4.2.3)', function (): void {
    [$bank, $staff, $unit] = aliquotFixture();

    app(AliquotUnitAction::class)->handle($unit, ['volume_ml' => 100], $staff);
    app(AliquotUnitAction::class)->handle($unit->refresh(), ['volume_ml' => 150], $staff);

    // 500 mL unit, 100 and 150 drawn off.
    expect($unit->refresh()->current_approx_volume_ml)->toBe(250)
        ->and($unit->max_approx_volume_ml)->toBe(500);
});

it('refuses a further aliquot larger than what is left in the parent (R4.2.3)', function (): void {
    [$bank, $staff, $unit] = aliquotFixture();

    app(AliquotUnitAction::class)->handle($unit, ['volume_ml' => 450], $staff);

    expect(fn () => app(AliquotUnitAction::class)->handle($unit->refresh(), ['volume_ml' => 100], $staff))
        ->toThrow(ValidationException::class);
});

it('refuses to split a unit that has not passed screening (R4.2.3)', function (): void {
    [$bank, $staff, $unit] = aliquotFixture(BloodUnitStatus::Quarantined);

    expect(fn () => app(AliquotUnitAction::class)->handle($unit, ['volume_ml' => 100], $staff))
        ->toThrow(ValidationException::class);

    expect(BloodUnit::count())->toBe(1);
});
