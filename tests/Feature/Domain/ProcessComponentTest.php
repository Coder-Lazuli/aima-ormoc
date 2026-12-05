<?php

use App\Actions\ProcessComponentAction;
use App\Enums\BloodComponent;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DerivationType;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.2 — component processing.
|
| A whole-blood unit may yield one, several, or zero components. Matching
| against request slots happens once, at the moment processing completes, and
| follows the compatibility chart up to Compatible (B88), never a Caution match.
*/

function processFixture(BloodUnitStatus $status = BloodUnitStatus::Processing): array
{
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    return [$bank, $staff, T::unit($bank, $staff, $status)];
}

function componentPayload(array $overrides = []): array
{
    return [
        'components' => [[
            'component' => 'PACKED_RBC',
            'volume_ml' => 250,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'additive_solution' => 'SAGM',
        ]],
        ...$overrides,
    ];
}

beforeEach(function (): void {
    T::seedReferenceData();
});

it('closes out a processing root and yields quarantined children', function (): void {
    [$bank, $staff, $unit] = processFixture();

    $children = app(ProcessComponentAction::class)->handle($unit, componentPayload(), $staff);

    expect($children)->toHaveCount(1);

    $child = $children->first();

    // R4.2.2: a produced child awaits the shared donation screening result.
    expect($child->status)->toBe(BloodUnitStatus::Quarantined)
        ->and($child->derivation_type)->toBe(DerivationType::ComponentProcessing)
        ->and($child->component)->toBe('PACKED_RBC')
        ->and($child->parent_id)->toBe($unit->serial_number)
        ->and($child->root_id)->toBe($unit->root_id)
        // A component does not share the whole-blood shelf life.
        ->and($child->expiration->toDateTimeString())->not->toBe($unit->expiration->toDateTimeString());

    // The root becomes terminal and never changes status again.
    expect($unit->refresh()->status)->toBe(BloodUnitStatus::ProcessedToComponent)
        ->and($unit->timeline()->pluck('action')->all())->toBe([BloodUnitAction::ProcessedToComponent]);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('accepts a zero-component yield as a final outcome', function (): void {
    [$bank, $staff, $unit] = processFixture();

    $children = app(ProcessComponentAction::class)->handle($unit, componentPayload(['components' => []]), $staff);

    expect($children)->toBeEmpty()
        ->and($unit->refresh()->status)->toBe(BloodUnitStatus::ProcessedToComponent);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('yields several components in one transaction', function (): void {
    [$bank, $staff, $unit] = processFixture();

    $children = app(ProcessComponentAction::class)->handle($unit, componentPayload(['components' => [
        ['component' => 'PACKED_RBC', 'volume_ml' => 250, 'min_temp_c' => 1, 'max_temp_c' => 6, 'additive_solution' => 'SAGM'],
        ['component' => 'PLATELETS', 'volume_ml' => 60, 'min_temp_c' => 20, 'max_temp_c' => 24],
    ]]), $staff);

    expect($children)->toHaveCount(2)
        ->and($children->pluck('component')->all())->toBe(['PACKED_RBC', 'PLATELETS'])
        ->and($children->pluck('root_id')->unique()->all())->toBe([$unit->root_id]);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses to yield a whole-blood unit as a component', function (): void {
    // WHOLE_BLOOD is served by the QUARANTINED collection path, which is the
    // whole point of the collection decision being made at collection.
    [$bank, $staff, $unit] = processFixture();

    expect(fn () => app(ProcessComponentAction::class)->handle($unit, componentPayload(['components' => [[
        'component' => 'WHOLE_BLOOD',
        'volume_ml' => 450,
        'min_temp_c' => 1,
        'max_temp_c' => 6,
    ]]]), $staff))->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses to process a unit that was not collected into processing', function (): void {
    [$bank, $staff, $unit] = processFixture(BloodUnitStatus::Quarantined);

    expect(fn () => app(ProcessComponentAction::class)->handle($unit, componentPayload(), $staff))
        ->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('links a matching child to an open slot on the linked request', function (): void {
    [$bank, $staff, $unit] = processFixture();

    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'PACKED_RBC');

    $unit->update(['request_id' => $request->getKey()]);

    $child = app(ProcessComponentAction::class)->handle($unit->fresh(), componentPayload(), $staff)->first();

    expect($child->refresh()->request_unit_id)->toBe($slot->getKey())
        ->and($child->request_id)->toBe($request->getKey())
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::ScreeningUnit);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('leaves a child with no open slot as fully untagged inventory', function (): void {
    [$bank, $staff, $unit] = processFixture();

    // The request wants a component this donation will not produce.
    $request = T::request($bank, $staff);
    T::requestUnit($request, 'PLATELETS');

    $unit->update(['request_id' => $request->getKey()]);

    $child = app(ProcessComponentAction::class)->handle($unit->fresh(), componentPayload(), $staff)->first();

    // R4.2.2: no association at all, so there is no ambiguous in-between state.
    // The provenance is still reachable through the root.
    expect($child->refresh()->request_id)->toBeNull()
        ->and($child->request_unit_id)->toBeNull()
        ->and($child->root_id)->toBe($unit->root_id)
        ->and($child->status)->toBe(BloodUnitStatus::Quarantined);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('links a processed component to the request only on exactly its blood type and Rh (R4.2.2)', function (string $component, string $requestType, string $requestRh, bool $linked): void {
    [$bank, $staff, $unit] = processFixture();

    // The unit is O POSITIVE.
    $request = T::request($bank, $staff, $requestType, $requestRh);
    $slot = T::requestUnit($request, $component);

    $unit->update(['request_id' => $request->getKey()]);

    $child = app(ProcessComponentAction::class)->handle($unit->fresh(), componentPayload([
        'components' => [['component' => $component, 'volume_ml' => 200, 'min_temp_c' => BloodComponent::from($component)->storageRangeC()[0], 'max_temp_c' => BloodComponent::from($component)->storageRangeC()[1], 'additive_solution' => $component === 'PACKED_RBC' ? 'SAGM' : null]],
    ]), $staff)->first();

    expect($child->refresh()->request_id === $request->getKey())->toBe($linked)
        ->and($slot->refresh()->status !== RequestUnitStatus::Pending)->toBe($linked);
})->with([
    'red cells, the same type and Rh' => ['PACKED_RBC', 'O', 'POSITIVE', true],
    'red cells, another Rh' => ['PACKED_RBC', 'O', 'NEGATIVE', false],
    'red cells, another ABO group' => ['PACKED_RBC', 'A', 'POSITIVE', false],
    'platelets, the same type and Rh' => ['PLATELETS', 'O', 'POSITIVE', true],
    'platelets, another ABO group' => ['PLATELETS', 'A', 'POSITIVE', false],
    'plasma, the same type and Rh' => ['FRESH_FROZEN_PLASMA', 'O', 'POSITIVE', true],
    'plasma, another Rh' => ['FRESH_FROZEN_PLASMA', 'O', 'NEGATIVE', false],
]);

it('leaves a component untagged when the rh factor does not exactly match', function (): void {
    [$bank, $staff, $unit] = processFixture();

    $request = T::request($bank, $staff, 'O', 'NEGATIVE');
    $slot = T::requestUnit($request, 'PACKED_RBC');

    $unit->update(['request_id' => $request->getKey()]);

    $child = app(ProcessComponentAction::class)->handle($unit->fresh(), componentPayload(), $staff)->first();

    expect($child->refresh()->request_id)->toBeNull()
        ->and($child->request_unit_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('recomputes the request status from its remaining slots', function (): void {
    [$bank, $staff, $unit] = processFixture();

    $request = T::request($bank, $staff, published: true);
    $filled = T::requestUnit($request, 'PACKED_RBC');
    T::requestUnit($request, 'PLATELETS');

    $unit->update(['request_id' => $request->getKey()]);

    app(ProcessComponentAction::class)->handle($unit->fresh(), componentPayload(), $staff);

    $slotActions = BloodRequestUnit::findOrFail($filled->getKey())
        ->timeline()
        ->pluck('action')
        ->all();

    expect($slotActions)->toContain(RequestUnitAction::ScreeningUnit);
});

it('sets each component\'s expiry from the unit\'s collection and keeps one volume as both volumes (R4.2.2)', function (): void {
    [$bank, $staff, $unit] = processFixture();
    $collected = now()->subDay()->startOfMinute();
    $unit->update(['collection' => $collected, 'anticoagulant' => 'CPD']);

    $children = app(ProcessComponentAction::class)->handle($unit->fresh(), ['components' => [
        ['component' => 'PACKED_RBC', 'volume_ml' => 280, 'min_temp_c' => 1, 'max_temp_c' => 6, 'additive_solution' => 'NONE'],
        ['component' => 'PLATELETS', 'volume_ml' => 60, 'min_temp_c' => 20, 'max_temp_c' => 24],
        ['component' => 'FRESH_FROZEN_PLASMA', 'volume_ml' => 240, 'min_temp_c' => -30, 'max_temp_c' => -18],
    ]], $staff)->keyBy('component');

    expect($children['PACKED_RBC']->expiration->equalTo($collected->copy()->addDays(21)))->toBeTrue()
        ->and($children['PLATELETS']->expiration->equalTo($collected->copy()->addDays(5)))->toBeTrue()
        ->and($children['FRESH_FROZEN_PLASMA']->expiration->equalTo($collected->copy()->addDays(365)))->toBeTrue()
        ->and($children['PACKED_RBC']->max_approx_volume_ml)->toBe(280)
        ->and($children['PACKED_RBC']->current_approx_volume_ml)->toBe(280);
});

it('refuses the same component twice in one processing (R4.2.2)', function (): void {
    [$bank, $staff, $unit] = processFixture();

    expect(fn () => app(ProcessComponentAction::class)->handle($unit, ['components' => [
        ['component' => 'PLATELETS', 'volume_ml' => 60, 'min_temp_c' => 20, 'max_temp_c' => 24],
        ['component' => 'PLATELETS', 'volume_ml' => 60, 'min_temp_c' => 20, 'max_temp_c' => 24],
    ]], $staff))->toThrow(ValidationException::class);
});

it('dates packed RBC by its additive solution and keeps the additive on the unit (R4.2.2)', function (): void {
    [$bank, $staff, $unit] = processFixture();
    $collected = now()->subDay()->startOfMinute();
    $unit->update(['collection' => $collected, 'anticoagulant' => 'CPD']);

    $child = app(ProcessComponentAction::class)->handle($unit->fresh(), ['components' => [
        ['component' => 'PACKED_RBC', 'volume_ml' => 280, 'min_temp_c' => 1, 'max_temp_c' => 6, 'additive_solution' => 'SAGM'],
    ]], $staff)->first();

    expect($child->additive_solution)->toBe('SAGM')
        ->and($child->expiration->equalTo($collected->copy()->addDays(42)))->toBeTrue();
});

it('refuses a packed RBC line with no additive choice, and an additive on any other component (R4.2.2)', function (array $line): void {
    [$bank, $staff, $unit] = processFixture();

    expect(fn () => app(ProcessComponentAction::class)->handle($unit, ['components' => [$line]], $staff))
        ->toThrow(ValidationException::class);
})->with([
    'packed RBC without an additive' => [['component' => 'PACKED_RBC', 'volume_ml' => 280, 'min_temp_c' => 1, 'max_temp_c' => 6]],
    'platelets with an additive' => [['component' => 'PLATELETS', 'volume_ml' => 60, 'min_temp_c' => 20, 'max_temp_c' => 24, 'additive_solution' => 'SAGM']],
]);

it('records the processing at the time staff state, never in the future or before the unit\'s previous event (R4.2.2)', function (): void {
    [$bank, $staff, $unit] = processFixture();
    $collectedAt = now()->subHours(5)->startOfMinute();
    $unit->timeline()->create([
        'action' => BloodUnitAction::Collected,
        'recorded_by' => $staff->getKey(),
        'bsf_verified_id_at_time' => $bank->getKey(),
        'description' => 'Collected.',
        'occured_at' => $collectedAt,
    ]);
    $line = ['component' => 'PLATELETS', 'volume_ml' => 60, 'min_temp_c' => 20, 'max_temp_c' => 24];

    foreach ([now()->addHour(), $collectedAt->copy()->subMinutes(10)] as $refused) {
        expect(fn () => app(ProcessComponentAction::class)->handle($unit->fresh(), ['components' => [$line], 'occurred_at' => $refused->toDateTimeString()], $staff))
            ->toThrow(ValidationException::class);
    }

    $stated = now()->subHours(2)->startOfMinute();
    $child = app(ProcessComponentAction::class)->handle($unit->fresh(), ['components' => [$line], 'occurred_at' => $stated->toDateTimeString()], $staff)->first();

    expect($unit->timeline()->where('action', BloodUnitAction::ProcessedToComponent)->first()->occured_at->equalTo($stated))->toBeTrue()
        ->and($child->timeline()->first()->occured_at->equalTo($stated))->toBeTrue();
});

it('keeps each component\'s own storage temperatures, held to that component\'s range (R4.2.2)', function (): void {
    [$bank, $staff, $unit] = processFixture();

    $children = app(ProcessComponentAction::class)->handle($unit, ['components' => [
        ['component' => 'PACKED_RBC', 'volume_ml' => 280, 'additive_solution' => 'SAGM', 'min_temp_c' => 2, 'max_temp_c' => 5],
        ['component' => 'PLATELETS', 'volume_ml' => 60, 'min_temp_c' => 20, 'max_temp_c' => 24],
    ]], $staff)->keyBy('component');

    expect($children['PACKED_RBC']->only(['min_temp_c', 'max_temp_c']))->toBe(['min_temp_c' => 2, 'max_temp_c' => 5])
        ->and($children['PLATELETS']->only(['min_temp_c', 'max_temp_c']))->toBe(['min_temp_c' => 20, 'max_temp_c' => 24]);
});

it('refuses a storage temperature outside the component\'s range or a minimum above the maximum (R4.2.2)', function (array $line): void {
    [$bank, $staff, $unit] = processFixture();

    expect(fn () => app(ProcessComponentAction::class)->handle($unit, ['components' => [$line]], $staff))
        ->toThrow(ValidationException::class);
})->with([
    'platelets kept as cold as red cells' => [['component' => 'PLATELETS', 'volume_ml' => 60, 'min_temp_c' => 1, 'max_temp_c' => 6]],
    'minimum above the maximum' => [['component' => 'PACKED_RBC', 'volume_ml' => 280, 'additive_solution' => 'SAGM', 'min_temp_c' => 5, 'max_temp_c' => 3]],
]);

it('refuses to record the components once the collected unit has expired, and holds it for discard (R4.2.2, R4.2.8, B79)', function (): void {
    [, $staff, $unit] = processFixture();
    // Past its expiration, but the timer has not reached it yet.
    $unit->update(['expiration' => now()->subMinute()]);

    expect(fn () => app(ProcessComponentAction::class)->handle($unit, componentPayload(), $staff))
        ->toThrow(ValidationException::class, 'expired');

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and(BloodUnit::query()->where('parent_id', $unit->getKey())->count())->toBe(0);
});
