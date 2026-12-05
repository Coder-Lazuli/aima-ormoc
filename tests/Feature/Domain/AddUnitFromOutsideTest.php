<?php

use App\Actions\AddUnitFromOutsideAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfKind;
use App\Enums\BsfStaffRole;
use App\Enums\BsfStatus;
use App\Models\BloodServiceFacility;
use App\Models\BloodUnit;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.9 — a unit that was never collected or processed inside this system.
|
| The distinguishing properties of this path: no donation_attempts row, the
| unit is its own root, the non-reactive attestation is a precondition rather
| than a later step, and an already-expired unit lands at TO_DISCARD.
*/

function outsideUnitPayload(BloodServiceFacility $source, array $overrides = []): array
{
    return [
        'type' => 'O',
        'rh_factor' => 'POSITIVE',
        'component' => 'WHOLE_BLOOD',
        'anticoagulant' => 'CPDA_1',
        'source_bsf_id' => $source->getKey(),
        'collection' => now()->subDays(3)->toDateTimeString(),
        'expiration' => now()->addDays(32)->toDateTimeString(),
        'max_approx_volume_ml' => 450,
        'current_approx_volume_ml' => 450,
        'min_temp_c' => 2,
        'max_temp_c' => 6,
        'non_reactive_confirmed' => true,
        ...$overrides,
    ];
}

beforeEach(function (): void {
    T::seedReferenceData();
});

it('adds an outside-sourced unit already screened, with no in-system lineage', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    $unit = app(AddUnitFromOutsideAction::class)->handle(outsideUnitPayload(T::sourceFacility()), $staff);

    // R4.2.9: non-reactive is the only state this path can create, so all five
    // markers are false rather than left NULL.
    expect($unit->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->donor_id)->toBeNull()
        ->and($unit->malaria)->toBeFalse()
        ->and($unit->syphilis_tpha)->toBeFalse()
        ->and($unit->hbsag)->toBeFalse()
        ->and($unit->hiv_ag_ab)->toBeFalse()
        ->and($unit->anti_hcv)->toBeFalse()
        ->and($unit->final_screened_at)->not->toBeNull()
        // No in-system lineage exists to point back through.
        ->and($unit->root_id)->toBe($unit->serial_number)
        ->and($unit->parent_id)->toBeNull()
        ->and($unit->derivation_type)->toBeNull()
        // Custody is the adding facility; the source is only recorded.
        ->and($unit->kept_by_verified_bsf)->toBe($bank->getKey());
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('records ADDED as the unit first and only pre-stored entry', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $source = T::sourceFacility();

    $unit = app(AddUnitFromOutsideAction::class)->handle(outsideUnitPayload($source), $staff);

    $rows = $unit->timeline()->get();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->action)->toBe(BloodUnitAction::Added)
        ->and($rows[0]->recorded_by)->toBe($staff->getKey())
        ->and($rows[0]->bsf_verified_id_at_time)->toBe($bank->getKey())
        ->and($unit->source_bsf_id)->toBe($source->getKey());
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('holds an already-expired unit for discard instead of storing it', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    $unit = app(AddUnitFromOutsideAction::class)->handle(outsideUnitPayload(T::sourceFacility(), [
        'collection' => now()->subDays(60)->toDateTimeString(),
        'expiration' => now()->subDay()->toDateTimeString(),
    ]), $staff);

    expect($unit->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($unit->timeline()->first()->description)->toContain('Already past expiration');
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses the add unless the non-reactive attestation is confirmed', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    expect(fn () => app(AddUnitFromOutsideAction::class)->handle(
        outsideUnitPayload(T::sourceFacility(), ['non_reactive_confirmed' => false]),
        $staff,
    ))->toThrow(ValidationException::class);

    expect(BloodUnit::count())->toBe(0);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('rejects a current volume larger than the maximum volume', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    expect(fn () => app(AddUnitFromOutsideAction::class)->handle(
        outsideUnitPayload(T::sourceFacility(), ['max_approx_volume_ml' => 200, 'current_approx_volume_ml' => 300]),
        $staff,
    ))->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('surfaces a duplicate external product code as a form error rather than a 500', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $source = T::sourceFacility();

    app(AddUnitFromOutsideAction::class)->handle(
        outsideUnitPayload($source, ['external_din' => 'W12345-6789', 'external_product_code' => 'E0336']),
        $staff,
    );

    expect(fn () => app(AddUnitFromOutsideAction::class)->handle(
        outsideUnitPayload($source, ['external_din' => 'W12345-6789', 'external_product_code' => 'E0336']),
        $staff,
    ))->toThrow(ValidationException::class);

    expect(BloodUnit::count())->toBe(1);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('lets any active staff account at any verified facility add a unit', function (): void {
    // R4.2.9 opens intake to STAFF, not ADMINISTRATOR, and to blood stations
    // as well as blood banks.
    $station = T::facility('Ormoc Blood Station', BsfKind::BloodStation);
    $staff = T::staff(T::user(T::profile()), $station, BsfStaffRole::Staff->value);

    $unit = app(AddUnitFromOutsideAction::class)->handle(outsideUnitPayload(T::sourceFacility()), $staff);

    expect($unit->kept_by_verified_bsf)->toBe($station->getKey());
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses the add from a suspended account or an inactive facility', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $source = T::sourceFacility();

    $staff->update(['suspended' => true]);
    expect(fn () => app(AddUnitFromOutsideAction::class)->handle(outsideUnitPayload($source), $staff->fresh()))
        ->toThrow(AuthorizationException::class);

    $staff->update(['suspended' => false]);
    // BsfVerified stamps updated_by from the authenticated user, so decommissioning
    // the facility needs one.
    $this->actingAs(User::findOrFail($staff->user_id));
    $bank->update(['status' => BsfStatus::Decommissioned]);
    expect(fn () => app(AddUnitFromOutsideAction::class)->handle(outsideUnitPayload($source), $staff->fresh()))
        ->toThrow(AuthorizationException::class);

    expect(BloodUnit::count())->toBe(0);
});

it('rejects a minimum temperature above the maximum, a future collection, and an expiry before collection (R4.2.9)', function (array $override): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $source = T::sourceFacility();

    expect(fn () => app(AddUnitFromOutsideAction::class)->handle(outsideUnitPayload($source, $override), $staff))
        ->toThrow(ValidationException::class);
})->with([
    'min above max' => [['min_temp_c' => 8, 'max_temp_c' => 2]],
    'collected in the future' => [['collection' => '2999-01-01 00:00:00', 'expiration' => '2999-02-01 00:00:00']],
    'expires before collected' => [['collection' => '2026-01-10 00:00:00', 'expiration' => '2026-01-05 00:00:00']],
]);

it('takes any whole-degree temperatures from an outside unit as long as the minimum is not above the maximum (R4.2.9)', function (string $component, int $min, int $max, bool $accepted): void {
    $staff = T::staff(T::user(T::profile()), T::facility('Ormoc Blood Bank'));
    $add = fn () => app(AddUnitFromOutsideAction::class)->handle(
        outsideUnitPayload(T::sourceFacility(), ['component' => $component, 'min_temp_c' => $min, 'max_temp_c' => $max]),
        $staff,
    );

    if ($accepted) {
        expect($add())->min_temp_c->toBe($min)->max_temp_c->toBe($max);

        return;
    }

    expect($add)->toThrow(ValidationException::class);
    expect(BloodUnit::count())->toBe(0);
})->with([
    'whole blood, the range' => ['WHOLE_BLOOD', 1, 6, true],
    'whole blood, narrowed' => ['WHOLE_BLOOD', 3, 4, true],
    'whole blood, beyond the range' => ['WHOLE_BLOOD', 0, 8, true],
    'platelets, kept cold' => ['PLATELETS', 1, 6, true],
    'plasma, warmer than frozen' => ['FRESH_FROZEN_PLASMA', -30, -10, true],
    'whole blood, minimum above maximum' => ['WHOLE_BLOOD', 5, 4, false],
    'plasma, minimum above maximum' => ['FRESH_FROZEN_PLASMA', -10, -20, false],
    'a typing slip beyond any sensible temperature' => ['WHOLE_BLOOD', 1, 60, false],
]);

it('keeps the additive solution of an outside packed RBC unit and refuses one without it (R4.2.9)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $source = T::sourceFacility();

    $unit = app(AddUnitFromOutsideAction::class)->handle(
        outsideUnitPayload($source, ['component' => 'PACKED_RBC', 'additive_solution' => 'AS_3']),
        $staff,
    );

    expect($unit->additive_solution)->toBe('AS_3');

    expect(fn () => app(AddUnitFromOutsideAction::class)->handle(
        outsideUnitPayload($source, ['component' => 'PACKED_RBC']),
        $staff,
    ))->toThrow(ValidationException::class);
});

it('refuses an additive solution on a component that is not packed RBC (R4.2.9)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    expect(fn () => app(AddUnitFromOutsideAction::class)->handle(
        outsideUnitPayload(T::sourceFacility(), ['additive_solution' => 'SAGM']),
        $staff,
    ))->toThrow(ValidationException::class);
});

it('keeps an optional note on the unit\'s Added entry, blank as none (R4.2.9)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    $withNote = app(AddUnitFromOutsideAction::class)->handle(outsideUnitPayload(T::sourceFacility(), ['notes' => '  Bag slightly warm on arrival.  ']), $staff);
    $blank = app(AddUnitFromOutsideAction::class)->handle(outsideUnitPayload(T::sourceFacility('Second Partner'), ['notes' => '   ']), $staff);

    expect($withNote->timeline()->where('action', BloodUnitAction::Added)->firstOrFail()->notes)->toBe('Bag slightly warm on arrival.')
        ->and($blank->timeline()->where('action', BloodUnitAction::Added)->firstOrFail()->notes)->toBeNull();
});

it('refuses an outside number that is already the other kind on another unit, since the scan reads a number as a serial number or a DIN (R4.2.9, R8.1)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $source = T::sourceFacility();
    $action = app(AddUnitFromOutsideAction::class);

    $action->handle(outsideUnitPayload($source, ['external_serial_number' => 'SER-100']), $staff);
    $action->handle(outsideUnitPayload($source, ['external_din' => 'DIN-200', 'external_product_code' => 'E0001']), $staff);

    // A serial number that is another unit's DIN, and a DIN that is another unit's serial number.
    expect(fn () => $action->handle(outsideUnitPayload($source, ['external_serial_number' => 'DIN-200']), $staff))
        ->toThrow(ValidationException::class, 'already a DIN')
        ->and(fn () => $action->handle(outsideUnitPayload($source, ['external_din' => 'SER-100', 'external_product_code' => 'E0009']), $staff))
        ->toThrow(ValidationException::class, 'already a serial number');

    // A sibling component of the same DIN is still allowed, and a UUID-shaped outside number is not restricted.
    $action->handle(outsideUnitPayload($source, ['external_din' => 'DIN-200', 'external_product_code' => 'E0002']), $staff);
    $action->handle(outsideUnitPayload($source, ['external_serial_number' => '11111111-2222-4333-8444-555555555555']), $staff);

    expect(BloodUnit::query()->count())->toBe(4);
});
