<?php

use App\Actions\AddUnitFromOutsideAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\CreateBloodUnit;
use App\Models\BloodUnit;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\BloodUnitFixtures as T;

/*
 * R4.2.9 — adding external units starts by identifying the unit. One the
 * system has seen before is a return and is confirmed, not retyped; one still
 * in the system cannot be added again; the rest are new, carrying the DIN and
 * product code that identified them.
 */

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

/** A unit that left the system, ready to come back. */
function unitOutOfSystem(object $test, array $attributes = []): BloodUnit
{
    $stored = T::screenedUnit($test->bank, $test->staff, BloodUnitStatus::Stored, $attributes);
    $destination = T::facility('Kananga Receiving Bank '.Str::random(6));

    $reserved = T::setAside($stored, $destination, $test->staff);

    return app(TransferBloodUnitAction::class)->dispatch($reserved, $test->staff, leavesSystem: true);
}

it('starts at the identify step and shows no unit details yet (R4.2.9)', function (): void {
    Livewire::test(CreateBloodUnit::class)
        ->assertSet('step', 'identify')
        ->assertSchemaComponentHidden('source_bsf_id', 'form')
        ->assertSchemaComponentVisible('identified_by', 'form');
});

it('finds a unit that left the system by serial number and offers its return, not a new entry (R4.2.9)', function (): void {
    $unit = unitOutOfSystem($this);

    $page = Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'serial', 'serial_lookup' => $unit->serial_number])
        ->call('lookUp')
        ->assertSet('step', 'reentry')
        ->assertSet('reentrySerial', $unit->serial_number);

    $page->call('confirmReentry');

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->fresh()->kept_by_verified_bsf)->toBe($this->bank->getKey())
        ->and(BloodUnit::query()->count())->toBe(1);
});

it('finds a returning unit by its DIN and product code (R4.2.9)', function (): void {
    $unit = unitOutOfSystem($this, ['external_din' => 'W1234-24-123456', 'external_product_code' => 'E0336V00']);

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'label', 'external_din' => 'W1234-24-123456', 'external_product_code' => 'E0336V00'])
        ->call('lookUp')
        ->assertSet('step', 'reentry')
        ->assertSet('reentrySerial', $unit->serial_number);
});

it('refuses a unit that is still in the system, whoever holds it (R4.2.9)', function (): void {
    $own = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    $otherBank = T::facility('Other Blood Bank');
    $otherStaff = T::staff(T::user(T::profile()), $otherBank);
    $elsewhere = T::unit($otherBank, $otherStaff, BloodUnitStatus::Stored, [
        'external_din' => 'W9999-24-000001',
        'external_product_code' => 'E0336V00',
    ]);

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'serial', 'serial_lookup' => $own->serial_number])
        ->call('lookUp')
        ->assertHasErrors(['data.serial_lookup'])
        ->assertSet('step', 'identify');

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'label', 'external_din' => 'W9999-24-000001', 'external_product_code' => 'E0336V00'])
        ->call('lookUp')
        ->assertHasErrors(['data.external_din'])
        ->assertSet('step', 'identify');
});

it('takes an unknown plain serial number as a new unit carrying that serial number (R4.2.9)', function (): void {
    $source = T::facility('Partner Blood Bank')->bsf;

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'serial', 'serial_lookup' => 'PRC-77-0042'])
        ->call('lookUp')
        ->assertSet('step', 'new')
        ->assertSet('outsideSerial', 'PRC-77-0042')
        ->fillForm([
            'blood_type' => 'A+',
            'component' => 'WHOLE_BLOOD',
            'anticoagulant' => 'CPDA_1',
            'source_bsf_id' => $source->getKey(),
            'collection' => now()->subDays(3),
            'expiration' => now()->addDays(32),
            'max_approx_volume_ml' => 450,
            'current_approx_volume_ml' => 450,
            'min_temp_c' => 2,
            'max_temp_c' => 6,
            'non_reactive_confirmed' => true,
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(BloodUnit::query()->sole()->external_serial_number)->toBe('PRC-77-0042');
});

it('finds a returning unit by the plain serial number it arrived with, the system serial first (R4.2.9)', function (): void {
    $unit = unitOutOfSystem($this, ['external_serial_number' => 'PRC-77-0099']);

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'serial', 'serial_lookup' => 'PRC-77-0099'])
        ->call('lookUp')
        ->assertSet('step', 'reentry')
        ->assertSet('reentrySerial', $unit->serial_number);
});

it('points a DIN typed as a serial number to the DIN choice instead of creating a unit (R4.2.9)', function (): void {
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'external_din' => 'W3333-24-000001',
        'external_product_code' => 'E0336V00',
    ]);

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'serial', 'serial_lookup' => 'W3333-24-000001'])
        ->call('lookUp')
        ->assertHasErrors(['data.serial_lookup'])
        ->assertSet('step', 'identify');
});

it('asks for the non-reactive attestation on the return of a unit that left quarantined, and stores it once given (R4.2.9)', function (): void {
    $unit = T::unit($this->bank, $this->staff, BloodUnitStatus::TransferredOutOfSystem);

    $page = Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'serial', 'serial_lookup' => $unit->serial_number])
        ->call('lookUp')
        ->assertSet('step', 'reentry')
        ->assertFormFieldIsVisible('non_reactive_confirmed');

    $page->call('confirmReentry');
    expect($unit->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem);

    $page->fillForm(['non_reactive_confirmed' => true])->call('confirmReentry');
    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->fresh()->final_screened_at)->not->toBeNull();
});

it('does not ask for the attestation on the return of a unit that was screened (R4.2.9)', function (): void {
    $unit = unitOutOfSystem($this);

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'serial', 'serial_lookup' => $unit->serial_number])
        ->call('lookUp')
        ->assertSet('step', 'reentry')
        ->assertFormFieldIsHidden('non_reactive_confirmed');
});

it('locks everything on a return except the current volume, which it will not let rise (R4.2.9)', function (): void {
    $unit = unitOutOfSystem($this);
    $unit->update(['current_approx_volume_ml' => 300]);

    $page = Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'serial', 'serial_lookup' => $unit->serial_number])
        ->call('lookUp')
        ->assertSet('step', 'reentry')
        ->assertFormSet(['current_approx_volume_ml' => 300])
        ->assertFormFieldIsDisabled('component')
        ->assertFormFieldIsDisabled('expiration')
        ->assertFormFieldIsDisabled('max_approx_volume_ml')
        ->assertFormFieldIsEnabled('current_approx_volume_ml');

    $page->fillForm(['current_approx_volume_ml' => 320])
        ->call('confirmReentry')
        ->assertHasErrors();

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem);

    $page->fillForm(['current_approx_volume_ml' => 280])
        ->call('confirmReentry');

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->fresh()->current_approx_volume_ml)->toBe(280);
});
it('carries an unknown DIN and product code into a new unit (R4.2.9)', function (): void {
    $source = T::facility('Partner Blood Bank')->bsf;

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'label', 'external_din' => 'W5555-24-000777', 'external_product_code' => 'E0382V00'])
        ->call('lookUp')
        ->assertSet('step', 'new')
        ->assertSet('din', 'W5555-24-000777')
        ->assertSet('productCode', 'E0382V00')
        ->fillForm([
            'blood_type' => 'O+',
            'component' => 'PACKED_RBC',
            'additive_solution' => 'SAGM',
            'anticoagulant' => 'CPDA_1',
            'source_bsf_id' => $source->getKey(),
            'collection' => now()->subDays(3),
            'expiration' => now()->addDays(32),
            'max_approx_volume_ml' => 300,
            'current_approx_volume_ml' => 300,
            'min_temp_c' => 2,
            'max_temp_c' => 6,
            'non_reactive_confirmed' => true,
        ])
        ->call('submit')
        ->assertHasNoFormErrors();

    $unit = BloodUnit::query()->sole();

    expect($unit->external_din)->toBe('W5555-24-000777')
        ->and($unit->external_product_code)->toBe('E0382V00');
});

it('allows components of one donation to share a DIN and refuses the same pair twice (R4.2.9)', function (): void {
    $source = T::facility('Partner Blood Bank')->bsf;
    $payload = fn (array $extra): array => [
        'type' => 'O',
        'rh_factor' => 'POSITIVE',
        'component' => 'PACKED_RBC',
        'additive_solution' => 'SAGM',
        'anticoagulant' => 'CPDA_1',
        'source_bsf_id' => $source->getKey(),
        'collection' => now()->subDays(2)->toDateTimeString(),
        'expiration' => now()->addDays(30)->toDateTimeString(),
        'max_approx_volume_ml' => 300,
        'current_approx_volume_ml' => 300,
        'min_temp_c' => 2,
        'max_temp_c' => 6,
        'non_reactive_confirmed' => true,
        ...$extra,
    ];

    $action = app(AddUnitFromOutsideAction::class);

    $action->handle($payload(['external_din' => 'W1111-24-000001', 'external_product_code' => 'E0336V00']), $this->staff);
    $action->handle($payload(['external_din' => 'W1111-24-000001', 'external_product_code' => 'E0382V00']), $this->staff);

    expect(BloodUnit::query()->count())->toBe(2)
        ->and(fn () => $action->handle($payload(['external_din' => 'W1111-24-000001', 'external_product_code' => 'E0382V00']), $this->staff))
        ->toThrow(ValidationException::class);
});

it('refuses a DIN without a product code, or the reverse (R4.2.9)', function (): void {
    $source = T::facility('Partner Blood Bank')->bsf;

    $data = [
        'type' => 'O',
        'rh_factor' => 'POSITIVE',
        'component' => 'PACKED_RBC',
        'additive_solution' => 'SAGM',
        'anticoagulant' => 'CPDA_1',
        'source_bsf_id' => $source->getKey(),
        'collection' => now()->subDays(2)->toDateTimeString(),
        'expiration' => now()->addDays(30)->toDateTimeString(),
        'max_approx_volume_ml' => 300,
        'current_approx_volume_ml' => 300,
        'min_temp_c' => 2,
        'max_temp_c' => 6,
        'non_reactive_confirmed' => true,
    ];

    expect(fn () => app(AddUnitFromOutsideAction::class)->handle([...$data, 'external_din' => 'W1111-24-000009'], $this->staff))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(AddUnitFromOutsideAction::class)->handle([...$data, 'external_product_code' => 'E0336V00'], $this->staff))
        ->toThrow(ValidationException::class);
});

it('refuses the same outside serial number twice, and a serial number together with a DIN (R4.2.9)', function (): void {
    $source = T::facility('Partner Blood Bank')->bsf;
    $payload = fn (array $extra): array => [
        'type' => 'O',
        'rh_factor' => 'POSITIVE',
        'component' => 'WHOLE_BLOOD',
        'anticoagulant' => 'CPDA_1',
        'source_bsf_id' => $source->getKey(),
        'collection' => now()->subDays(2)->toDateTimeString(),
        'expiration' => now()->addDays(30)->toDateTimeString(),
        'max_approx_volume_ml' => 450,
        'current_approx_volume_ml' => 450,
        'min_temp_c' => 2,
        'max_temp_c' => 6,
        'non_reactive_confirmed' => true,
        ...$extra,
    ];

    $action = app(AddUnitFromOutsideAction::class);
    $action->handle($payload(['external_serial_number' => 'PRC-77-0001']), $this->staff);

    expect(fn () => $action->handle($payload(['external_serial_number' => 'PRC-77-0001']), $this->staff))
        ->toThrow(ValidationException::class)
        ->and(fn () => $action->handle($payload(['external_serial_number' => 'PRC-77-0002', 'external_din' => 'W1-24-1', 'external_product_code' => 'E0336V00']), $this->staff))
        ->toThrow(ValidationException::class);
});

it('shows the system serial number on a return, whatever outside number the unit has (R4.2.9)', function (): void {
    $inHouse = unitOutOfSystem($this);

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'serial', 'serial_lookup' => $inHouse->serial_number])
        ->call('lookUp')
        ->assertSet('step', 'reentry')
        ->assertSeeHtml('System serial number')
        ->assertSeeHtml($inHouse->serial_number);

    $labelled = unitOutOfSystem($this, ['external_din' => 'W4444-24-000001', 'external_product_code' => 'E0336V00']);

    Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'label', 'external_din' => 'W4444-24-000001', 'external_product_code' => 'E0336V00'])
        ->call('lookUp')
        ->assertSet('step', 'reentry')
        ->assertSeeHtml('System serial number')
        ->assertSeeHtml($labelled->serial_number)
        ->assertSeeHtml('W4444-24-000001');
});

it('starts a new unit at whole blood and resets volume, storage range and expiry when its component changes (R4.2.9)', function (): void {
    $page = Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'label', 'external_din' => 'W9999-24-000001', 'external_product_code' => 'E0336V00'])
        ->call('lookUp')
        ->assertSet('step', 'new')
        ->assertFormSet(['blood_type' => 'A+', 'component' => 'WHOLE_BLOOD', 'max_approx_volume_ml' => 450, 'current_approx_volume_ml' => 450, 'min_temp_c' => 1, 'max_temp_c' => 6]);
    $component = $page->instance()->form->getComponent('component');
    $node = (new ExecutableFinder)->find('node');

    if ($node === null) {
        $this->markTestSkipped('node is not available on this machine.');
    }

    $process = new Process([$node, '-e', <<<'JS'
        const assert = require('node:assert/strict');
        const scripts = JSON.parse(require('node:fs').readFileSync(0, 'utf8'));
        const cases = [
            ['PACKED_RBC', 300, 1, 6, '2026-02-05 09:00:00'],
            ['PLATELETS', 60, 20, 24, '2026-01-06 09:00:00'],
            ['FRESH_FROZEN_PLASMA', 250, -30, -18, '2027-01-01 09:00:00'],
            ['WHOLE_BLOOD', 450, 1, 6, '2026-02-05 09:00:00'],
        ];
        const state = { anticoagulant: 'CPDA_1', collection: '2026-01-01 09:00:00' };
        for (const [component, volume, min, max, expiration] of cases) {
            Object.assign(state, { component, max_approx_volume_ml: 999, current_approx_volume_ml: 100, min_temp_c: 99, max_temp_c: 100 });
            for (const script of scripts) {
                new Function('$state', '$get', '$set', script)(component, key => state[key], (key, value) => { state[key] = value; });
            }
            assert.equal(state.max_approx_volume_ml, volume);
            assert.equal(state.current_approx_volume_ml, volume);
            assert.equal(state.min_temp_c, min);
            assert.equal(state.max_temp_c, max);
            assert.equal(state.expiration, expiration);
        }
        JS], base_path());
    $process->setInput(json_encode($component->getAfterStateUpdatedJs(), JSON_THROW_ON_ERROR));
    $process->run();

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
});

it('never shows a dropdown option that is not the form\'s value, including after going back and starting again (R4.2.9)', function (): void {
    $page = Livewire::test(CreateBloodUnit::class)
        ->fillForm(['identified_by' => 'label', 'external_din' => 'W9999-24-000001', 'external_product_code' => 'E0336V00'])
        ->call('lookUp')
        ->assertFormSet(['blood_type' => 'A+', 'component' => 'WHOLE_BLOOD', 'anticoagulant' => 'CPDA_1']);

    $page->call('startOver')
        ->fillForm(['identified_by' => 'label', 'external_din' => 'W9999-24-000002', 'external_product_code' => 'E0336V00'])
        ->call('lookUp')
        ->assertFormSet(['blood_type' => 'A+', 'component' => 'WHOLE_BLOOD', 'anticoagulant' => 'CPDA_1']);
});
