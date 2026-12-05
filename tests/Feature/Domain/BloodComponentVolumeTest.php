<?php

use App\Enums\BloodComponent;

it('dates whole blood and packed RBC by the anticoagulant, and platelets and plasma not by it (R4.2.9)', function (): void {
    foreach ([BloodComponent::WholeBlood, BloodComponent::PackedRbc] as $component) {
        expect($component->shelfLifeDays('CPDA_1'))->toBe(35)
            ->and($component->shelfLifeDays('CPD'))->toBe(21)
            ->and($component->shelfLifeDays('ACD'))->toBe(21);
    }

    foreach (['CPDA_1', 'CPD', 'ACD'] as $anticoagulant) {
        expect(BloodComponent::Platelets->shelfLifeDays($anticoagulant))->toBe(5)
            ->and(BloodComponent::FreshFrozenPlasma->shelfLifeDays($anticoagulant))->toBe(365);
    }
});
