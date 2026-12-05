<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\ReceiveTransferredUnitAction;
use App\Actions\ReturnBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\ContactKind;
use App\Filament\Facility\Resources\OutboundBatches\Pages\ViewOutboundBatch;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\BsfContact;
use App\Models\BsfVerified;
use App\Services\BloodUnits\BatchReceivingCopy;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, R7.4, B158 — the receiving copy of a batch the facility sends: a sheet for the receiving facility with the units that
| are ready under a heading for each blood type. Units still in screening are left off and the staff member is told; a facility
| without a contact is given one when printing. It shows no staff member, donor, DIN or outside serial number.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->user = T::user(T::profile('Clerk', 'Blood'));
    $this->staff = T::staff($this->user, $this->bank, 'ADMINISTRATOR');
    $this->peer = T::facility('Receiving Blood Bank');

    Filament::setCurrentPanel(Filament::getPanel('facility'));
    $this->actingAs($this->user, 'facility');
    Filament::setTenant($this->bank);
});

function rcUnit(object $test, string $type = 'O', string $rh = 'POSITIVE', string $component = 'WHOLE_BLOOD', BloodUnitStatus $status = BloodUnitStatus::Stored, array $overrides = []): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, ['type' => $type, 'rh_factor' => $rh, ...$overrides], $component);
}

function rcBatch(object $test, array $units, ?int $destination = null): BloodBatch
{
    return app(AddUnitsToBatchAction::class)->handle($test->staff, $destination ?? $test->peer->bsf_id, array_map(fn (BloodUnit $unit): string => (string) $unit->getKey(), $units))['batch'];
}

function rcContact(BsfVerified $facility, string $contact): void
{
    BsfContact::query()->create(['bsf_verified_id' => $facility->getKey(), 'contact' => $contact, 'kind' => ContactKind::Email, 'verified_at' => now(), 'created_at' => now()]);
}

it('lists the ready units under a heading for each blood type, each by component then expiration, and leaves a unit in screening off (R4.2.10)', function (): void {
    $platelets = rcUnit($this, 'O', 'POSITIVE', 'PLATELETS');
    $whole = rcUnit($this, 'O', 'POSITIVE', 'WHOLE_BLOOD');
    $negative = rcUnit($this, 'A', 'NEGATIVE');
    $screening = rcUnit($this, 'B', 'POSITIVE', 'WHOLE_BLOOD', BloodUnitStatus::Quarantined);
    $batch = rcBatch($this, [$platelets, $whole, $negative, $screening]);
    $copy = app(BatchReceivingCopy::class);

    $data = $copy->data($batch);

    expect(array_column($data['groups'], 'type'))->toBe(['O+', 'A-'])
        ->and(array_column($data['groups'][0]['units'], 'serial'))->toBe([(string) $whole->getKey(), (string) $platelets->getKey()])
        ->and($data['groups'][0]['count'])->toBe(2)
        ->and($data['total'])->toBe(3)
        ->and($copy->screeningCount($batch))->toBe(1)
        // The unit in screening is on no heading.
        ->and(collect($data['groups'])->pluck('units')->flatten(1)->pluck('serial')->all())->not->toContain((string) $screening->getKey());
});

it('ends with the sign-off lines of both facilities, each named in full, and a fixed units table that fits the page (R4.2.10)', function (): void {
    $batch = rcBatch($this, [rcUnit($this)]);

    $html = view('filament.facility.batch-receiving-copy', app(BatchReceivingCopy::class)->data($batch))->render();

    expect(substr_count($html, 'Authorized Personnel'))->toBe(2)
        ->and(substr_count($html, 'Signature over printed name.'))->toBe(2)
        ->and($html)->toContain($this->bank->full_name)
        ->and($html)->toContain($this->peer->full_name)
        ->and($html)->toContain('table-layout: fixed');
});

it('names no staff member and no outside number, shows the batch number as a QR code and a blank for the handover (R7.4)', function (): void {
    $unit = rcUnit($this, overrides: ['external_din' => 'SECRET-DIN', 'external_product_code' => 'SECRET-PRODUCT', 'external_serial_number' => 'SECRET-SERIAL']);
    $batch = rcBatch($this, [$unit]);

    $html = view('filament.facility.batch-receiving-copy', app(BatchReceivingCopy::class)->data($batch))->render();

    // Each unit has two boxes to tick by hand, under "Received" and "Not".
    expect(substr_count($html, 'class="box"'))->toBe(2)
        ->and($html)->toContain('>Received</th>')
        ->and($html)->toContain('>Not</th>')
        ->and($html)->toContain((string) $unit->getKey())
        ->and($html)->toContain((string) $batch->getKey())
        ->and($html)->toContain('<svg')
        ->and($html)->toContain('Handed to the courier on')
        ->and($html)->toContain('Printed on')
        ->and($html)->not->toContain('SECRET-DIN')
        ->and($html)->not->toContain('SECRET-PRODUCT')
        ->and($html)->not->toContain('SECRET-SERIAL')
        ->and($html)->not->toContain('Clerk');
});

it('names the facilities in full, the type growing smaller for a long name (R4.2.10)', function (): void {
    $batch = rcBatch($this, [rcUnit($this)]);
    $copy = app(BatchReceivingCopy::class);

    $data = $copy->data($batch);

    expect($data['sender']['name'])->toBe($this->bank->full_name)
        ->and($data['receiver']['name'])->toBe($this->peer->full_name);

    $this->peer->bsf->update(['full_name' => 'Department of Health Eastern Visayas Regional Hospital Blood Station and Transfusion Service']);

    expect($copy->data($batch->fresh())['receiver']['nameSize'])->toBe('8pt')
        ->and($data['sender']['nameSize'])->toBeIn(['12pt', '10.5pt', '9pt', '8pt']);
});

it('prints the contacts a facility lists, and asks for one only of a facility that lists none (R3.2, R3.7)', function (): void {
    $batch = rcBatch($this, [rcUnit($this)]);
    $copy = app(BatchReceivingCopy::class);

    // Neither lists a contact: both are asked for one.
    expect($copy->needsContact($batch))->toBe(['sender' => true, 'receiver' => true]);

    $data = $copy->data($batch, ['sender_contact' => '0917 000 0001', 'receiver_contact' => '0917 000 0002']);

    expect($data['sender']['contacts'])->toBe(['0917 000 0001'])
        ->and($data['receiver']['contacts'])->toBe(['0917 000 0002']);

    // A facility that lists contacts prints them, and what is typed for it is not used.
    rcContact($this->bank, 'blood@sending.example');
    rcContact($this->peer, '0917 555 0100');

    $data = $copy->data($batch, ['sender_contact' => 'typed', 'receiver_contact' => 'typed']);

    expect($copy->needsContact($batch))->toBe(['sender' => false, 'receiver' => false])
        ->and($data['sender']['contacts'])->toBe(['blood@sending.example'])
        ->and($data['receiver']['contacts'])->toBe(['0917 555 0100']);

    // An unverified facility has no contacts and no address: it is always asked.
    $unverified = T::unverifiedFacility();
    $paper = rcBatch($this, [rcUnit($this)], $unverified->bsf_id);

    expect($copy->needsContact($paper)['receiver'])->toBeTrue()
        ->and($copy->data($paper)['receiver']['address'])->toBeNull();
});

it('has no copy for a closed or cancelled batch or one with nothing ready, and lists units already with the courier (R4.2.10)', function (): void {
    $copy = app(BatchReceivingCopy::class);

    $waiting = rcBatch($this, [rcUnit($this, 'O', 'POSITIVE', 'WHOLE_BLOOD', BloodUnitStatus::Quarantined)]);

    expect($copy->blocker($waiting))->toContain('ready to print');

    $ready = rcBatch($this, [rcUnit($this)]);

    expect($copy->blocker($ready))->toBeNull();

    $moving = app(DispatchBatchAction::class)->handle($ready, $this->staff);

    expect($copy->blocker($moving))->toBeNull()
        ->and($copy->data($moving)['total'])->toBe(1);

    $moving->update(['status' => BloodBatchStatus::Closed->value]);

    expect($copy->blocker($moving->fresh()))->toContain('closed or cancelled');
});

it('still prints for a facility outside the network after the handoff, when the batch is closed and its units have gone with the courier (R4.2.10, R3.2)', function (): void {
    $unit = rcUnit($this);
    $outside = T::unverifiedFacility();
    $batch = rcBatch($this, [$unit], $outside->bsf_id);
    $copy = app(BatchReceivingCopy::class);

    $sent = app(DispatchBatchAction::class)->handle($batch, $this->staff);

    // Closed at the handoff, the unit out of the verified network, and the copy is not disabled.
    expect($sent->status)->toBe(BloodBatchStatus::Closed)
        ->and($unit->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem)
        ->and($copy->blocker($sent))->toBeNull()
        ->and($copy->data($sent)['total'])->toBe(1)
        ->and($copy->needsContact($sent)['receiver'])->toBeTrue();

    Livewire::test(ViewOutboundBatch::class, ['record' => $sent->getKey()])->assertActionEnabled('printReceivingCopy');

    // A closed batch for a verified facility still has none: the units were received or taken back.
    $verified = app(DispatchBatchAction::class)->handle(rcBatch($this, [rcUnit($this)]), $this->staff);
    $verified->update(['status' => BloodBatchStatus::Closed->value]);

    expect($copy->blocker($verified->fresh()))->toContain('closed or cancelled');
});

it('lists the units as they were handed over, however many have been received or come back since, and says when the system recorded the handoff (R4.2.10)', function (): void {
    $peerStaff = T::staff(T::user(T::profile('Receiver', 'Blood')), $this->peer, 'ADMINISTRATOR');
    $taken = rcUnit($this);
    $left = rcUnit($this, 'A', 'POSITIVE');
    $batch = rcBatch($this, [$taken, $left]);
    $copy = app(BatchReceivingCopy::class);

    // Before the handoff nothing is recorded yet.
    expect($copy->data($batch)['handoff'])->toBeNull();

    $sent = app(DispatchBatchAction::class)->handle($batch, $this->staff);
    $recorded = $sent->dispatched_at->format('M j, Y g:i A');

    // One unit is received and the sender takes the other back: the sheet still lists both, as they were handed over.
    app(ReceiveTransferredUnitAction::class)->handle($taken->fresh(), $this->peer, $peerStaff);
    app(ReturnBatchAction::class)->handle($sent->fresh(), $this->staff);

    $data = $copy->data($sent->fresh());

    expect($data['handoff'])->toBe($recorded)
        ->and($data['total'])->toBe(2)
        ->and(array_column($data['groups'], 'type'))->toBe(['O+', 'A+']);

    $html = view('filament.facility.batch-receiving-copy', $data)->render();

    expect($html)->toContain('System hand-off recorded at')
        ->and($html)->toContain($recorded)
        ->and($html)->toContain('as handed over');

    // Before the handoff the sheet says so.
    expect(view('filament.facility.batch-receiving-copy', $copy->data(rcBatch($this, [rcUnit($this)])))->render())->toContain('System hand-off not recorded yet');
});

it('still prints the unit that came back into the system after a handoff outside the network, as it was handed over (R4.2.10, R4.2.7)', function (): void {
    $peerStaff = T::staff(T::user(T::profile('Receiver', 'Blood')), $this->peer, 'ADMINISTRATOR');
    $unit = rcUnit($this);
    $sent = app(DispatchBatchAction::class)->handle(rcBatch($this, [$unit], T::unverifiedFacility()->bsf_id), $this->staff);

    // It re-enters through a verified facility, which takes it out of the batch.
    app(ReceiveTransferredUnitAction::class)->handle($unit->fresh(), $this->peer, $peerStaff, nonReactiveConfirmed: true);

    $copy = app(BatchReceivingCopy::class);

    expect($unit->fresh()->batch_id)->toBeNull()
        ->and($copy->blocker($sent->fresh()))->toBeNull()
        ->and($copy->data($sent->fresh())['total'])->toBe(1)
        ->and($copy->data($sent->fresh())['groups'][0]['units'][0]['serial'])->toBe((string) $unit->getKey());
});

it('prints from the batch page: disabled with the reason when there is nothing to print, and asked for a contact of a facility that lists none (R4.2.10)', function (): void {
    $waiting = rcBatch($this, [rcUnit($this, 'O', 'POSITIVE', 'WHOLE_BLOOD', BloodUnitStatus::Quarantined)]);

    Livewire::test(ViewOutboundBatch::class, ['record' => $waiting->getKey()])->assertActionDisabled('printReceivingCopy');

    $batch = rcBatch($this, [rcUnit($this), rcUnit($this, 'O', 'POSITIVE', 'WHOLE_BLOOD', BloodUnitStatus::Quarantined)]);

    // The units in screening are said, and neither facility lists a contact.
    Livewire::test(ViewOutboundBatch::class, ['record' => $batch->getKey()])
        ->assertActionEnabled('printReceivingCopy')
        ->mountAction('printReceivingCopy')
        ->assertSee('still in screening')
        ->callMountedAction()
        ->assertHasActionErrors(['sender_contact' => 'required', 'receiver_contact' => 'required']);

    Livewire::test(ViewOutboundBatch::class, ['record' => $batch->getKey()])
        ->callAction('printReceivingCopy', ['sender_contact' => '0917 000 0001', 'receiver_contact' => '0917 000 0002'])
        ->assertHasNoActionErrors();

    // Both list a contact and nothing is in screening: nothing is asked.
    rcContact($this->bank, 'blood@sending.example');
    rcContact($this->peer, '0917 555 0100');
    $clear = rcBatch($this, [rcUnit($this)]);

    Livewire::test(ViewOutboundBatch::class, ['record' => $clear->getKey()])
        ->callAction('printReceivingCopy')
        ->assertHasNoActionErrors();
});
