<?php

use App\Actions\AddUnitsToBatchAction;
use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Models\BloodBatch;
use App\Models\BloodUnit;
use App\Models\Notification;
use App\Services\BloodUnits\BatchUnitRules;
use App\Services\InventoryAvailability;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.10, B149 (slice 1a) — putting units into a batch for another facility's stock: a new batch or an open one, the units
| that pass the rules going in and the rest said with the reason, one entry on each unit and one on the batch, and one notice
| to the receiving facility for the whole submit.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Sending Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'STAFF');
    $this->peer = T::facility('Receiving Blood Bank');
    T::staff(T::user(T::profile('Receiver', 'Blood')), $this->peer, 'STAFF');
    $this->add = app(AddUnitsToBatchAction::class);
});

function stored(object $test, array $overrides = [], BloodUnitStatus $status = BloodUnitStatus::Stored): BloodUnit
{
    return T::unit($test->bank, $test->staff, $status, $overrides);
}

it('makes a batch for the facility and sets each unit aside in it, with an entry on the units and on the batch, and one notice', function (): void {
    $one = stored($this);
    $two = stored($this);

    $result = $this->add->handle($this->staff, $this->peer->bsf_id, [$one->getKey(), $two->getKey()], notes: '  For Monday.  ');
    $batch = $result['batch'];

    expect($batch->status)->toBe(BloodBatchStatus::Open)
        ->and($batch->target_kind)->toBe(BloodBatchTarget::Facility)
        ->and($batch->from_verified_bsf_id)->toBe($this->bank->getKey())
        ->and($batch->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and($result['added'])->toHaveCount(2)
        ->and($result['refused'])->toBe([]);

    foreach ([$one, $two] as $unit) {
        $unit = $unit->fresh();
        $entry = $unit->timeline()->where('action', BloodUnitAction::Reserved)->sole();

        expect($unit->batch_id)->toBe($batch->getKey())
            ->and($unit->destination_bsf_id)->toBe($this->peer->bsf_id)
            ->and($unit->status)->toBe(BloodUnitStatus::Stored)
            ->and($entry->batch_id)->toBe($batch->getKey())
            ->and($entry->notes)->toBe('For Monday.');
    }

    $created = $batch->timeline()->sole();

    expect($created->action)->toBe(BloodBatchAction::Created)
        ->and($created->details)->toBe(['units' => 2])
        ->and(Notification::query()->count())->toBe(1);
});

it('adds to an open batch of the same facility, with one more entry on it and one more notice', function (): void {
    $batch = $this->add->handle($this->staff, $this->peer->bsf_id, [stored($this)->getKey()])['batch'];
    $more = stored($this);

    $result = $this->add->handle($this->staff, $this->peer->bsf_id, [$more->getKey()], into: $batch);

    expect($result['batch']->is($batch))->toBeTrue()
        ->and($batch->fresh()->units()->count())->toBe(2)
        ->and($batch->fresh()->version)->toBe(2)
        ->and($batch->timeline()->pluck('action')->all())->toBe([BloodBatchAction::Created, BloodBatchAction::UnitsAdded])
        ->and($batch->timeline()->where('action', BloodBatchAction::UnitsAdded)->sole()->details)->toBe(['units' => 1])
        ->and(Notification::query()->count())->toBe(2);
});

it('lets a unit still in screening join, leaving its status, and refuses one still being processed (R4.2.10)', function (): void {
    $screening = stored($this, status: BloodUnitStatus::Quarantined);
    $processing = stored($this, status: BloodUnitStatus::Processing);

    $result = $this->add->handle($this->staff, $this->peer->bsf_id, [$screening->getKey(), $processing->getKey()]);

    expect($result['added']->pluck('serial_number')->all())->toBe([$screening->getKey()])
        ->and($result['refused'])->toBe([$processing->getKey() => 'Still being processed: its components are not made yet.'])
        ->and($screening->fresh()->status)->toBe(BloodUnitStatus::Quarantined)
        ->and($screening->fresh()->batch_id)->toBe($result['batch']->getKey())
        ->and($processing->fresh()->batch_id)->toBeNull()
        // Waiting for screening until the unit is stored.
        ->and($result['batch']->fresh()->stateLabel())->toBe('Waiting for screening');
});

it('goes through with the units that pass and says why for the others', function (): void {
    $ok = stored($this);
    $expired = stored($this, ['expiration' => now()->subDay()]);
    $inBatch = stored($this);
    $first = $this->add->handle($this->staff, $this->peer->bsf_id, [$inBatch->getKey()])['batch'];
    $reserved = stored($this, ['destination_bsf_id' => T::facility('Third Blood Bank')->bsf_id]);
    $theirs = T::unit($this->peer, T::staff(T::user(T::profile('Other', 'Clerk')), $this->peer, 'ADMINISTRATOR'), BloodUnitStatus::Stored);

    $result = $this->add->handle($this->staff, $this->peer->bsf_id, [
        $ok->getKey(), $expired->getKey(), $inBatch->getKey(), $reserved->getKey(), $theirs->getKey(), 'no-such-unit',
    ]);

    expect($result['added']->pluck('serial_number')->all())->toBe([$ok->getKey()])
        ->and($result['refused'])->toBe([
            $expired->getKey() => 'A unit that is to discard cannot be set aside.',
            $inBatch->getKey() => 'Already in batch '.$first->reference().'.',
            $reserved->getKey() => 'Already in batch '.$reserved->fresh()->batch->reference().'.',
            // Another facility's unit and a number that does not exist read the same: nothing about it is revealed.
            $theirs->getKey() => 'Not found among the units this facility holds.',
            'no-such-unit' => 'Not found among the units this facility holds.',
        ]);
});

it('creates nothing when no unit passes, and says why', function (): void {
    $expired = stored($this, ['expiration' => now()->subDay()]);

    expect(fn () => $this->add->handle($this->staff, $this->peer->bsf_id, [$expired->getKey()]))->toThrow(ValidationException::class, 'cannot be set aside');

    expect(BloodBatch::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('sets a unit aside like a reservation: it is no longer free stock (R4.2.7, R5.4)', function (): void {
    $unit = stored($this);

    expect(app(InventoryAvailability::class)->availableUnits($this->bank->getKey())->count())->toBe(1);

    $this->add->handle($this->staff, $this->peer->bsf_id, [$unit->getKey()]);

    expect(app(InventoryAvailability::class)->availableUnits($this->bank->getKey())->count())->toBe(0)
        ->and($unit->fresh()->isReserved())->toBeTrue();
});

it('refuses a facility that cannot be set aside for: this one, a suspended or decommissioned one, an unverified one since verified, an unknown one (R3.1, R3.2, R4.2.7)', function (string $case): void {
    $unit = stored($this);
    $suspended = T::facility('Suspended Blood Bank');
    $decommissioned = T::facility('Decommissioned Blood Bank');
    $frozen = T::unverifiedFacility();
    // Written straight: the model's own update asks for the administrator who did it, which is not the point here.
    DB::table('bsf_verified')->where('id', $suspended->getKey())->update(['status' => BsfStatus::Suspended->value]);
    DB::table('bsf_verified')->where('id', $decommissioned->getKey())->update(['status' => BsfStatus::Decommissioned->value]);
    DB::table('bsf_unverified')->where('id', $frozen->getKey())->update(['promoted_to_bsf_verified_id' => T::facility('Now Verified')->getKey(), 'promoted_at' => now()]);

    $destination = match ($case) {
        'this facility' => $this->bank->bsf_id,
        'a suspended facility' => $suspended->bsf_id,
        'a decommissioned facility' => $decommissioned->bsf_id,
        'an unverified facility since verified' => $frozen->bsf_id,
        'an unknown facility' => 999999,
    };

    expect(fn () => $this->add->handle($this->staff, $destination, [$unit->getKey()]))->toThrow(ValidationException::class);

    expect($unit->fresh()->batch_id)->toBeNull()
        ->and(BloodBatch::query()->count())->toBe(0);
})->with(['this facility', 'a suspended facility', 'a decommissioned facility', 'an unverified facility since verified', 'an unknown facility']);

it('sets units aside for an unverified facility, which has nobody here to tell', function (): void {
    $outside = T::unverifiedFacility();
    $unit = stored($this);

    $result = $this->add->handle($this->staff, $outside->bsf_id, [$unit->getKey()]);

    expect($result['batch']->destination_bsf_id)->toBe($outside->bsf_id)
        ->and($unit->fresh()->batch_id)->toBe($result['batch']->getKey())
        ->and(Notification::query()->count())->toBe(0);
});

it('adds only to an open batch of the sender, for the same facility and as seen (R4.2.10)', function (): void {
    $batch = $this->add->handle($this->staff, $this->peer->bsf_id, [stored($this)->getKey()])['batch'];
    $more = stored($this);

    // A courier has it: no longer changeable.
    $batch->update(['status' => BloodBatchStatus::InTransit->value]);
    expect(fn () => $this->add->handle($this->staff, $this->peer->bsf_id, [$more->getKey()], into: $batch))
        ->toThrow(ValidationException::class, 'courier');

    $batch->update(['status' => BloodBatchStatus::Open->value]);

    // Another facility's batch, or one for another target.
    expect(fn () => $this->add->handle($this->staff, T::facility('Third Blood Bank')->bsf_id, [$more->getKey()], into: $batch))
        ->toThrow(ValidationException::class, 'another target');

    $stranger = T::staff(T::user(T::profile('Stranger', 'Clerk')), $this->peer, 'STAFF');
    expect(fn () => $this->add->handle($stranger, $this->bank->bsf_id, [T::unit($this->peer, $stranger, BloodUnitStatus::Stored)->getKey()], into: $batch))
        ->toThrow(AuthorizationException::class);

    // The batch was changed since the staff member saw it.
    expect(fn () => $this->add->handle($this->staff, $this->peer->bsf_id, [$more->getKey()], into: $batch, baseVersion: 99))
        ->toThrow(ValidationException::class, 'changed by someone else');

    expect($more->fresh()->batch_id)->toBeNull();
});

it('finds a unit this facility holds by serial number, outside serial number, or DIN and product code, and no one else\'s', function (): void {
    $rules = app(BatchUnitRules::class);
    $plain = stored($this, ['external_serial_number' => 'EXT-001']);
    $labelled = stored($this, ['external_din' => 'W1234 26 000001', 'external_product_code' => 'E0001V00']);
    $theirs = T::unit($this->peer, T::staff(T::user(T::profile('Other', 'Clerk')), $this->peer, 'ADMINISTRATOR'), BloodUnitStatus::Stored, ['external_serial_number' => 'EXT-THEIRS']);
    $facility = (int) $this->bank->getKey();

    expect($rules->find($facility, $plain->getKey(), null, null)?->is($plain))->toBeTrue()
        ->and($rules->find($facility, 'EXT-001', null, null)?->is($plain))->toBeTrue()
        ->and($rules->find($facility, null, 'W1234 26 000001', 'E0001V00')?->is($labelled))->toBeTrue()
        // A DIN is never enough without its product code.
        ->and($rules->find($facility, null, 'W1234 26 000001', null))->toBeNull()
        ->and($rules->find($facility, $theirs->getKey(), null, null))->toBeNull()
        ->and($rules->find($facility, 'EXT-THEIRS', null, null))->toBeNull();
});
