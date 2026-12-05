<?php

use App\Actions\RecordCrossmatchResultAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\Pages\ViewBloodUnit;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.6 — what is left of the issuance surface on a blood unit: issuing is the request's now (Issue units, IssueRequestUnitsTest), so
| the unit page offers no Issue, and the return window and crossmatch are still its own.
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

/** @return array{0: BloodRequest, 1: BloodRequestUnit, 2: BloodUnit} */
function unitOnSlot(array $overrides = [], string $component = 'WHOLE_BLOOD'): array
{
    $staff = Filament::auth()->user()->bsfStaffAccount;
    $request = T::request($staff->bsfVerified, $staff);
    $slot = T::requestUnit($request, $component, RequestUnitStatus::OnSite->value);

    $unit = T::unit($staff->bsfVerified, $staff, BloodUnitStatus::Stored, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
        ...$overrides,
    ], $component);

    return [$request, $slot, $unit];
}

it('offers no Issue or Release from request on the unit page: issuing and releasing are the request\'s (R4.2.6, B162)', function (): void {
    [, , $unit] = unitOnSlot();
    app(RecordCrossmatchResultAction::class)->handle($unit, BloodRequest::query()->whereKey($unit->request_id)->value('patient_id'), 'PASSED', $this->staff);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])
        ->assertActionDoesNotExist('issue')
        ->assertActionDoesNotExist('releaseFromRequest');
});

it('offers Record crossmatch for every component of a stored unit on a slot (R4.2.5)', function (string $component): void {
    [, , $unit] = unitOnSlot(component: $component);

    Livewire::test(ViewBloodUnit::class, ['record' => $unit->getKey()])->assertActionVisible('recordCrossmatch');
})->with(['WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA']);
