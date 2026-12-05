<?php

use App\Actions\DispatchBatchAction;
use App\Actions\ReleaseUnitsFromBatchAction;
use App\Actions\ReservePaperRequestBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\Batches\Pages\CreateBatch;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\Notification;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, R5.2, B149 (slice 3) — an unverified facility's paper request is made with its batch in one submit, for the blood type
| the facility names: as many stored units of it as the facility has, of any component. All or nothing; the batch is never added
| to; the courier's handoff closes it. It is made on Create new batch.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->staffUser = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->staffUser, $this->bank, 'ADMINISTRATOR');
    $this->outside = T::unverifiedFacility();

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->staffUser, 'facility');
    Filament::setTenant($this->bank);
});

function stocked(object $test, string $component = 'WHOLE_BLOOD', array $overrides = [], BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, $overrides, $component);
}

function paperForm(object $test, array $units, array $overrides = []): array
{
    return [
        'kind' => 'paper',
        'paper_facility_id' => $test->outside->bsf_id,
        'paper_blood_group' => 'O+',
        'physician' => 'Dr. Lorna Reyes',
        'patient_name' => 'Maria Santos',
        'units' => array_map(fn (BloodUnit $unit): string => (string) $unit->getKey(), $units),
        'notes' => 'Paper request 114.',
        ...$overrides,
    ];
}

it('makes the paper request and its batch in one submit, one slot per unit, and tells nobody (R4.2.10, R5.2)', function (): void {
    $unit = stocked($this);

    Livewire::test(CreateBatch::class)
        ->fillForm(paperForm($this, [$unit]))
        ->call('submit')
        ->assertNotified()
        ->assertRedirect();

    $request = BloodRequest::query()->sole();
    $batch = BloodBatch::query()->sole();
    $slot = $request->units()->sole();

    expect($request)
        ->from_unverified_bsf_id->toBe($this->outside->getKey())
        ->patient_name->toBe('MARIA SANTOS')
        ->physician->toBe('DR. LORNA REYES')
        ->blood_type->toBe($unit->type)
        ->rh_factor->toBe($unit->rh_factor)
        ->published_at->toBeNull()
        ->and($slot->component)->toBe('WHOLE_BLOOD')
        ->and($slot->status)->toBe(RequestUnitStatus::ReadyForPickup)
        ->and($batch)
        ->status->toBe(BloodBatchStatus::Open)
        ->request_id->toBe($request->getKey())
        ->destination_bsf_id->toBe($this->outside->bsf_id)
        ->and($batch->stateLabel())->toBe('Ready for pickup')
        ->and($unit->fresh())
        ->batch_id->toBe($batch->getKey())
        ->request_unit_id->toBe($slot->getKey())
        ->destination_bsf_id->toBe($this->outside->bsf_id)
        ->and(Notification::query()->count())->toBe(0);
});

it('opens with the blood type the dropdown shows already chosen, so the paper request does not ask for it again (R5.2)', function (): void {
    $unit = stocked($this, overrides: ['type' => 'A', 'rh_factor' => 'POSITIVE']);

    // A+ is the first option; the form is filled as the page opens it, without the blood type typed in.
    $page = Livewire::test(CreateBatch::class)->assertSet('data.paper_blood_group', 'A+');

    $page->fillForm(['kind' => 'paper', 'paper_facility_id' => $this->outside->bsf_id, 'physician' => 'Dr. Reyes', 'patient_name' => 'Maria Santos', 'units' => [$unit->getKey()]])
        ->call('submit')
        ->assertHasNoFormErrors();

    expect(BloodRequest::query()->sole())->blood_type->toBe('A')->rh_factor->toBe('POSITIVE');
});

it('is for the blood type the facility names, with a slot for every unit whatever its component, however many (R4.2.10, R5.2)', function (): void {
    $units = [
        stocked($this, 'PACKED_RBC', ['type' => 'A', 'rh_factor' => 'NEGATIVE']),
        stocked($this, 'PACKED_RBC', ['type' => 'A', 'rh_factor' => 'NEGATIVE']),
        stocked($this, 'PACKED_RBC', ['type' => 'A', 'rh_factor' => 'NEGATIVE']),
        stocked($this, 'WHOLE_BLOOD', ['type' => 'A', 'rh_factor' => 'NEGATIVE']),
        stocked($this, 'PLATELETS', ['type' => 'A', 'rh_factor' => 'NEGATIVE']),
    ];

    Livewire::test(CreateBatch::class)->fillForm(paperForm($this, $units, ['paper_blood_group' => 'A-']))->call('submit')->assertRedirect();

    $request = BloodRequest::query()->sole();

    expect($request)->blood_type->toBe('A')->rh_factor->toBe('NEGATIVE')
        ->and($request->units()->pluck('component')->sort()->values()->all())->toBe(['PACKED_RBC', 'PACKED_RBC', 'PACKED_RBC', 'PLATELETS', 'WHOLE_BLOOD'])
        ->and($request->units()->where('status', RequestUnitStatus::ReadyForPickup->value)->count())->toBe(5)
        ->and(BloodBatch::query()->sole()->units()->count())->toBe(5);
});

it('is all or nothing: one unit that fails creates no request, no batch and sets nothing aside (R4.2.10)', function (): void {
    $good = stocked($this);
    $expired = stocked($this, 'PACKED_RBC', ['expiration' => now()->subDay()]);

    Livewire::test(CreateBatch::class)
        ->fillForm(paperForm($this, [$good, $expired]))
        ->call('submit')
        ->assertNotified('Nothing was reserved')
        ->assertNoRedirect();

    expect(BloodRequest::query()->count())->toBe(0)
        ->and(BloodBatch::query()->count())->toBe(0)
        ->and($good->fresh()->batch_id)->toBeNull()
        ->and($good->fresh()->isReserved())->toBeFalse();
});

it('answers each scan by the blood type the paper asks for, of any component, and takes stored units only (R4.2.10, R5.2)', function (): void {
    $whole = stocked($this, overrides: ['type' => 'O', 'rh_factor' => 'POSITIVE']);
    $rbc = stocked($this, 'PACKED_RBC', ['type' => 'O', 'rh_factor' => 'POSITIVE']);
    $rbcTwo = stocked($this, 'PACKED_RBC', ['type' => 'O', 'rh_factor' => 'POSITIVE']);
    $other = stocked($this, 'PLATELETS', ['type' => 'B', 'rh_factor' => 'NEGATIVE']);
    $screening = stocked($this, 'PLATELETS', ['type' => 'O', 'rh_factor' => 'POSITIVE'], BloodUnitStatus::Quarantined);

    $page = Livewire::test(CreateBatch::class)->set('data.kind', 'paper')->set('data.paper_blood_group', 'O+');
    $ask = fn (BloodUnit $unit, array $scanned = []): array => $page->instance()->checkScan('serial', $unit->getKey(), null, null, array_map(fn (BloodUnit $u): string => (string) $u->getKey(), $scanned));

    expect($ask($whole)['ok'])->toBeTrue()
        ->and($ask($rbc, [$whole])['ok'])->toBeTrue()
        ->and($ask($rbcTwo, [$whole, $rbc])['ok'])->toBeTrue()
        ->and($ask($other)['reason'])->toBe('Not the blood type the request asks for (O+).')
        ->and($ask($screening)['reason'])->toBe('Still in screening: a paper request takes stored units only.');
});

it('refuses on the submit what the scan refuses, with every reason, and creates nothing (R4.2.10, R5.2)', function (string $case): void {
    $rbc = stocked($this, 'PACKED_RBC');
    $other = stocked($this, 'PLATELETS', ['type' => 'B', 'rh_factor' => 'NEGATIVE']);
    $screening = stocked($this, 'PLATELETS', status: BloodUnitStatus::Quarantined);
    $held = stocked($this, 'PLATELETS', ['destination_bsf_id' => T::facility('Receiving Blood Bank')->bsf_id]);
    $otherBank = T::facility('Other Blood Bank');
    $theirs = T::unit($otherBank, T::staff(T::user(T::profile('Other', 'Clerk')), $otherBank, 'ADMINISTRATOR'), BloodUnitStatus::Stored);

    $units = match ($case) {
        'another blood type' => [$rbc, $other],
        'a unit in screening' => [$screening],
        'a unit reserved already' => [$held],
        'a unit another facility holds' => [$theirs],
    };

    // A unit set aside already is in a batch of its own, which is not this call's.
    $batchesBefore = BloodBatch::query()->count();

    expect(fn () => app(ReservePaperRequestBatchAction::class)->handle(
        $this->staff,
        $this->outside->bsf_id,
        ['physician' => 'Dr. Reyes', 'patient_name' => 'Maria Santos', 'paper_blood_group' => 'O+'],
        array_map(fn (BloodUnit $unit): string => (string) $unit->getKey(), $units),
    ))->toThrow(ValidationException::class);

    expect(BloodRequest::query()->count())->toBe(0)->and(BloodBatch::query()->count())->toBe($batchesBefore);
})->with([
    'another blood type', 'a unit in screening', 'a unit reserved already', 'a unit another facility holds',
]);

it('asks the unverified facility, the physician, the patient and the blood type, and refuses a verified facility (R5.1, R5.2)', function (string $case): void {
    $unit = stocked($this);

    $data = paperForm($this, [$unit]);
    $data = match ($case) {
        'no facility' => [...$data, 'paper_facility_id' => null],
        'no physician' => [...$data, 'physician' => ''],
        'no patient name' => [...$data, 'patient_name' => ''],
        'no blood type asked for' => [...$data, 'paper_blood_group' => null],
        'a verified facility' => [...$data, 'paper_facility_id' => T::facility('Verified Bank')->bsf_id],
    };

    Livewire::test(CreateBatch::class)->fillForm($data)->call('submit');

    expect(BloodRequest::query()->count())->toBe(0)->and($unit->fresh()->isReserved())->toBeFalse();
})->with(['no facility', 'no physician', 'no patient name', 'no blood type asked for', 'a verified facility']);

it('is closed by the courier\'s handoff, the slots read as sent out of the system, and nobody is told (R4.2.10, R5.2)', function (): void {
    $units = [stocked($this, 'PACKED_RBC'), stocked($this, 'PLATELETS')];

    Livewire::test(CreateBatch::class)->fillForm(paperForm($this, $units))->call('submit');

    $batch = app(DispatchBatchAction::class)->handle(BloodBatch::query()->sole(), $this->staff);

    expect($batch->status)->toBe(BloodBatchStatus::Closed)
        ->and(BloodRequest::query()->sole()->units()->pluck('status')->map->value->unique()->all())->toBe([RequestUnitStatus::TransferredOutOfSys->value])
        ->and(Notification::query()->count())->toBe(0);
});

it('releases one unit from an open paper batch and ends the batch when the last one goes (R4.2.10, R5.2)', function (): void {
    $units = [stocked($this, 'PACKED_RBC'), stocked($this, 'PLATELETS')];

    Livewire::test(CreateBatch::class)->fillForm(paperForm($this, $units))->call('submit');

    $batch = BloodBatch::query()->sole();

    app(ReleaseUnitsFromBatchAction::class)->handle($batch, [(string) $units[0]->getKey()], $this->staff, 'Wrong unit.');

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Open)
        ->and($batch->units()->count())->toBe(1)
        ->and($units[0]->fresh())->batch_id->toBeNull()->request_unit_id->toBeNull();

    app(ReleaseUnitsFromBatchAction::class)->handle($batch->fresh(), [(string) $units[1]->getKey()], $this->staff, 'Not needed.');

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($units[1]->fresh()->batch_id)->toBeNull()
        ->and(Notification::query()->count())->toBe(0);
});
