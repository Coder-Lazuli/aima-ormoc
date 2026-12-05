<?php

use App\Enums\BloodUnitStatus;
use App\Services\BloodUnits\UnitLabel;
use Tests\Support\BloodUnitFixtures as T;

/*
| R8.2 — Blood Unit Label Printing: when the full label is allowed, and what it names.
| Who may print (custody) is BloodUnitPolicy's rule, covered in BloodUnitLabelActionsTest.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'STAFF');
});

it('allows the full label on a screened unit with every marker non-reactive (R8.2)', function (): void {
    expect(app(UnitLabel::class)->fullLabelBlocker(T::screenedUnit($this->bank, $this->staff)))->toBeNull();
});

it('refuses the full label until the screening result is recorded (R8.2)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff, overrides: ['final_screened_at' => null]);

    expect(app(UnitLabel::class)->fullLabelBlocker($unit))->not->toBeNull();
});

it('refuses the full label when a marker is reactive or was never recorded (R8.2)', function (string $marker, ?bool $value): void {
    $unit = T::screenedUnit($this->bank, $this->staff, overrides: [$marker => $value]);

    expect(app(UnitLabel::class)->fullLabelBlocker($unit))->not->toBeNull();
})->with(function (): Generator {
    foreach (['malaria', 'syphilis_tpha', 'hbsag', 'hiv_ag_ab', 'anti_hcv'] as $marker) {
        yield "$marker reactive" => [$marker, true];
        yield "$marker not recorded" => [$marker, null];
    }
});

it('refuses the full label once the unit is held for discard, discarded or made into components, whatever its markers (R8.2)', function (BloodUnitStatus $status): void {
    expect(app(UnitLabel::class)->fullLabelBlocker(T::screenedUnit($this->bank, $this->staff, $status)))->not->toBeNull();
})->with([
    'held for discard' => BloodUnitStatus::ToDiscard,
    'discarded' => BloodUnitStatus::Discarded,
    'made into components' => BloodUnitStatus::ProcessedToComponent,
]);

it('names the facility the unit came from, not the one holding it now (R8.2)', function (): void {
    $origin = T::facility('Maasin Blood Bank');
    $unit = T::screenedUnit($this->bank, $this->staff, overrides: ['source_bsf_id' => $origin->bsf_id]);

    expect(app(UnitLabel::class)->facilityName($unit->fresh()))->toBe('Maasin Blood Bank');
});

it('states the maximum volume, not what is left after an aliquot was drawn off (R8.2)', function (): void {
    $unit = T::screenedUnit($this->bank, $this->staff, overrides: ['max_approx_volume_ml' => 450, 'current_approx_volume_ml' => 150]);

    expect(app(UnitLabel::class)->fields($unit)['volume'])->toBe('450');
});

it('prints the additive solution of packed RBC and nothing for any other component (R8.2)', function (): void {
    $labels = app(UnitLabel::class);

    expect($labels->fields(T::screenedUnit($this->bank, $this->staff, component: 'PACKED_RBC'))['additive'])->toBe('SAGM')
        ->and($labels->fields(T::screenedUnit($this->bank, $this->staff, component: 'PLATELETS'))['additive'])->toBeNull();
});

it('draws a QR code of the serial number, the number Scan unit code looks a unit up by (R8.1, R8.2)', function (): void {
    $labels = app(UnitLabel::class);
    $unit = T::screenedUnit($this->bank, $this->staff);
    $other = T::screenedUnit($this->bank, $this->staff);

    // Drawn from the serial alone: the same unit always gives the same code and another unit a different one.
    expect($labels->qrCode($unit))->toStartWith('<svg')
        ->and($labels->qrCode($unit))->toBe($labels->qrCode($unit))
        ->and($labels->qrCode($unit))->not->toBe($labels->qrCode($other));
});
