<?php

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitResource;
use App\Filament\Facility\Resources\BloodUnits\BloodUnitSchema;
use App\Filament\Facility\Resources\BloodUnits\Pages\CreateBloodUnit;
use App\Filament\Facility\Resources\BloodUnits\Pages\ListBloodUnits;
use App\Models\BloodUnit;
use App\Services\BloodUnits\BloodUnitAttention;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.9's staff entry surface.
|
| The panel scope is custody, not facility kind: a facility sees the units it
| currently holds, and a blood station holds and manages stock it did not
| collect, so intake is not bank-only.
*/

beforeEach(function (): void {
    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');

    Filament::setTenant($this->bank);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('narrows Our Units by blood type, by one or several components, and to Stored Unreserved stock (R4.2)', function (): void {
    $free = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $negative = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['type' => 'A', 'rh_factor' => 'NEGATIVE']);
    $platelets = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [], 'PLATELETS');
    $plasma = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [], 'FRESH_FROZEN_PLASMA');
    $spoken = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::facility('Other Blood Bank')->bsf_id]);

    Livewire::test(ListBloodUnits::class)
        ->filterTable('blood_type', 'A|NEGATIVE')
        ->assertCanSeeTableRecords([$negative])
        ->assertCanNotSeeTableRecords([$free, $platelets, $spoken]);

    // Several components at once: a request asking for more than one looks at all of them together.
    Livewire::test(ListBloodUnits::class)
        ->filterTable('component', ['components' => ['PLATELETS', 'FRESH_FROZEN_PLASMA']])
        ->assertCanSeeTableRecords([$platelets, $plasma])
        ->assertCanNotSeeTableRecords([$free, $negative]);

    // Not reserved leaves out stock that is spoken for.
    Livewire::test(ListBloodUnits::class)
        ->set('activeTab', 'all')
        ->assertCanSeeTableRecords([$free, $spoken])
        ->filterTable('availability', ['availability' => 'unreserved'])
        ->assertCanSeeTableRecords([$free, $negative])
        ->assertCanNotSeeTableRecords([$spoken]);
});

it('narrows by availability on the All and Stored tabs only (R4.2)', function (): void {
    $free = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $spoken = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::facility('Other Blood Bank')->bsf_id]);
    $issued = T::unit($this->bank, $this->staff, BloodUnitStatus::Issued);

    // The choice, still ticked from another tab, must not hide what that tab lists.
    Livewire::test(ListBloodUnits::class)
        ->set('activeTab', 'terminal')
        ->filterTable('availability', ['availability' => 'unreserved'])
        ->assertCanSeeTableRecords([$issued]);

    Livewire::test(ListBloodUnits::class)
        ->set('activeTab', 'all')
        ->filterTable('availability', ['availability' => 'unreserved'])
        ->assertCanSeeTableRecords([$free])
        ->assertCanNotSeeTableRecords([$spoken]);
});

it('opens on the Stored tab unless a link names another (R4.2)', function (): void {
    $stored = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $quarantined = T::unit($this->bank, $this->staff, BloodUnitStatus::Quarantined);

    Livewire::test(ListBloodUnits::class)
        ->assertSet('activeTab', 'stored')
        ->assertCanSeeTableRecords([$stored])
        ->assertCanNotSeeTableRecords([$quarantined]);

    Livewire::withQueryParams(['tab' => 'quarantined_processing'])->test(ListBloodUnits::class)
        ->assertSet('activeTab', 'quarantined_processing')
        ->assertCanSeeTableRecords([$quarantined]);
});

it('lists only the units the tenant currently holds', function (): void {
    $held = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    $otherBank = T::facility('Other Blood Bank');
    $otherStaff = T::staff(T::user(T::profile()), $otherBank);
    $elsewhere = T::unit($otherBank, $otherStaff, BloodUnitStatus::Stored);

    Livewire::test(ListBloodUnits::class)
        ->assertCanSeeTableRecords([$held])
        ->assertCanNotSeeTableRecords([$elsewhere]);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('lists a stored unit that is spoken for as Reserved, and stock that is free as Stored (R4.2.2)', function (): void {
    // R4.2.2: "reserved" stays a display distinction, so the unit's own status is untouched; the list gives it a status
    // of its own so it reads differently from stock free to use. A unit past its expiration is held for discard, not reserved.
    $destination = T::facility('Other Blood Bank');
    $plain = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $setAside = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => $destination->bsf_id]);
    $expired = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, [
        'destination_bsf_id' => $destination->bsf_id,
        'expiration' => now()->subDay(),
    ]);

    Livewire::test(ListBloodUnits::class)
        ->set('activeTab', 'all')
        ->assertTableColumnStateSet('status', BloodUnitStatus::Stored, $plain)
        ->assertTableColumnStateSet('status', 'Reserved', $setAside)
        ->assertTableColumnStateSet('status', BloodUnitStatus::ToDiscard, $expired);

    expect($setAside->fresh()->status)->toBe(BloodUnitStatus::Stored);
});
beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses the panel to staff of another facility than the tenant', function (): void {
    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank, 'ADMINISTRATOR');

    $this->actingAs($outsider->user, 'facility');
    Filament::setTenant($this->bank);

    expect(BloodUnitResource::canViewAny())->toBeFalse();
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses the create page to a suspended account', function (): void {
    $this->staff->update(['suspended' => true]);

    expect(BloodUnitResource::canCreate())->toBeFalse()
        ->and(BloodUnitResource::canAddFromOutside())->toBeFalse();

    Livewire::test(CreateBloodUnit::class)->assertForbidden();
});

it('shows the outside-unit intake action to active facility staff', function (): void {
    Livewire::test(ListBloodUnits::class)
        ->assertActionVisible('create');
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('adds a unit through the form and shows it in the list', function (): void {
    // The source select only offers facilities with an ACTIVE verified record.
    $source = T::facility('Partner Blood Bank')->bsf;

    Livewire::test(CreateBloodUnit::class)
        ->set('step', 'new')
        ->fillForm([
            'blood_type' => 'O+',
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

    $unit = BloodUnit::query()->sole();

    expect($unit->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->kept_by_verified_bsf)->toBe($this->bank->getKey())
        ->and($unit->root_id)->toBe($unit->serial_number);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('will not create a unit without the non-reactive attestation', function (): void {
    $source = T::facility('Partner Blood Bank')->bsf;

    Livewire::test(CreateBloodUnit::class)
        ->set('step', 'new')
        ->fillForm([
            'blood_type' => 'O+',
            'component' => 'WHOLE_BLOOD',
            'anticoagulant' => 'CPDA_1',
            'source_bsf_id' => $source->getKey(),
            'collection' => now()->subDays(3),
            'expiration' => now()->addDays(32),
            'max_approx_volume_ml' => 450,
            'current_approx_volume_ml' => 450,
            'min_temp_c' => 2,
            'max_temp_c' => 6,
        ])
        ->call('submit')
        ->assertHasFormErrors(['non_reactive_confirmed']);

    expect(BloodUnit::count())->toBe(0);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('splits the single blood type choice into the stored type and Rh factor (R4.2.9)', function (): void {
    $split = fn (string $choice): array => BloodUnitSchema::splitBloodType(['blood_type' => $choice]);

    expect($split('AB-'))->toBe(['type' => 'AB', 'rh_factor' => 'NEGATIVE'])
        ->and($split('O+'))->toBe(['type' => 'O', 'rh_factor' => 'POSITIVE'])
        ->and($split('A+'))->toBe(['type' => 'A', 'rh_factor' => 'POSITIVE']);
});

it('shows each unit\'s latest event time as Updated, and sorts by it (R4.2, R7.4)', function (): void {
    // The clock stands still, so the stored times and the one compared with them cannot fall in different seconds.
    $this->freezeTime();

    $stamp = fn (BloodUnit $unit, string $when) => $unit->timeline()->create([
        'action' => BloodUnitAction::Collected,
        'recorded_by' => $this->staff->getKey(),
        'bsf_verified_id_at_time' => $this->bank->getKey(),
        'description' => 'Collected.',
        'occured_at' => $when,
    ]);

    $early = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $late = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    // The later-recorded unit is the one whose last event happened first.
    $stamp($early, now()->subDays(2)->toDateTimeString());
    $stamp($early, now()->subDay()->toDateTimeString());
    $stamp($late, now()->subDays(3)->toDateTimeString());
    // An entry another facility wrote while it held the unit is not this facility's to see.
    $late->timeline()->create([
        'action' => BloodUnitAction::Stored,
        'recorded_by' => $this->staff->getKey(),
        'bsf_verified_id_at_time' => T::facility('Other Blood Bank')->getKey(),
        'description' => 'Stored.',
        'occured_at' => now()->subHour()->toDateTimeString(),
    ]);

    $list = Livewire::test(ListBloodUnits::class)->sortTable('last_event_at', 'desc');
    $records = $list->instance()->getTableRecords();

    expect($records->pluck('serial_number')->all())->toBe([$early->serial_number, $late->serial_number])
        ->and(Carbon::parse($records->first()->last_event_at)->equalTo(now()->subDay()->startOfSecond()))->toBeTrue();
});

it('shows a unit past its expiration as awaiting discard before the timer has settled it (R4.2.8)', function (): void {
    $late = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['expiration' => now()->subHour()]);
    $fresh = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);

    $tab = fn (string $name): array => Livewire::test(ListBloodUnits::class)
        ->set('activeTab', $name)
        ->instance()
        ->getTableRecords()
        ->pluck('serial_number')
        ->all();

    // The list never writes: the row is still stored, and is shown as it is about to be.
    expect($late->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($late->fresh()->displayStatus())->toBe(BloodUnitStatus::ToDiscard)
        ->and($tab('to_discard'))->toBe([$late->serial_number])
        ->and($tab('stored'))->toBe([$fresh->serial_number])
        ->and($tab('all'))->toContain($late->serial_number)
        ->and(app(BloodUnitAttention::class)->counts($this->bank)['to_discard'])->toBe(1);
});

it('offers Reserved or not, Reserved and Not reserved on the All tab, and Reserved or not narrows nothing (R4.2)', function (): void {
    $free = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored);
    $inBatch = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::facility('Other Blood Bank')->bsf_id]);
    $onRequest = T::unit($this->bank, $this->staff, BloodUnitStatus::Stored, ['request_unit_id' => T::requestUnit(T::request($this->bank, $this->staff))->getKey()]);

    Livewire::test(ListBloodUnits::class)
        ->set('activeTab', 'all')
        ->filterTable('availability', ['availability' => 'any'])
        ->assertCanSeeTableRecords([$free, $inBatch, $onRequest])
        ->filterTable('availability', ['availability' => 'reserved'])
        ->assertCanSeeTableRecords([$inBatch, $onRequest])
        ->assertCanNotSeeTableRecords([$free])
        ->filterTable('availability', ['availability' => 'unreserved'])
        ->assertCanSeeTableRecords([$free])
        ->assertCanNotSeeTableRecords([$inBatch, $onRequest]);
});
