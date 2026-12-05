<?php

use App\Enums\BloodUnitStatus;
use App\Models\BloodUnit;
use Filament\Facades\Filament;
use Tests\Support\BloodUnitFixtures as T;

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->otherBank = T::facility('Other Blood Bank');

    $this->staffUser = T::user(T::profile('Clerk', 'Ormoc'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

it('shows only the viewing facility units through the scope', function (): void {
    $ownUnit = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $otherUnit = T::unit($this->otherBank, $this->staff, BloodUnitStatus::Stored);

    $visible = BloodUnit::query()->visibleTo($this->bank->id)->get();

    expect($visible)->toHaveCount(1)
        ->and($visible->first()->serial_number)->toBe($ownUnit->serial_number);
});

it('returns nothing when no facility is in scope', function (): void {
    T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    expect(BloodUnit::query()->visibleTo(null)->get())->toHaveCount(0);
});
