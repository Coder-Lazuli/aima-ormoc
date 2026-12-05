<?php

use App\Actions\DiscardBloodUnitAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodUnit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.8 — confirming physical disposal.
|
| TO_DISCARD is a conclusion; DISCARDED is the fact that the bag was actually
| destroyed, and it is the true terminal state. R4.2.8 puts no role
| restriction on the confirmation, but custody still applies.
*/

beforeEach(function (): void {
    T::seedReferenceData();
});

it('confirms disposal of a unit awaiting discard', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::ToDiscard);

    $discarded = app(DiscardBloodUnitAction::class)->handle($unit, $staff, 'Autoclave cycle 4.');

    expect($discarded->status)->toBe(BloodUnitStatus::Discarded)
        ->and($discarded->timeline()->pluck('action')->all())->toBe([BloodUnitAction::Discarded])
        ->and($discarded->timeline()->first()->notes)->toBe('Autoclave cycle 4.');
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses to discard a closed unit, or one handed over, whatever the reason (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    foreach ([BloodUnitStatus::Issued, BloodUnitStatus::IssuedUnreturned, BloodUnitStatus::ProcessedToComponent, BloodUnitStatus::Discarded, BloodUnitStatus::InTransit, BloodUnitStatus::TransferredOutOfSystem] as $status) {
        $unit = T::unit($bank, $staff, $status);

        expect(fn () => app(DiscardBloodUnitAction::class)->handle($unit, $staff, 'Reason given.'))
            ->toThrow(ValidationException::class);
    }

    expect(BloodUnit::query()->where('status', BloodUnitStatus::Discarded)->count())->toBe(1);
});

it('discards a unit that is not awaiting discard only with a reason, which is kept on the entry (R4.2.8)', function (BloodUnitStatus $status): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, $status);

    foreach ([null, '   '] as $missing) {
        expect(fn () => app(DiscardBloodUnitAction::class)->handle($unit, $staff, $missing))
            ->toThrow(ValidationException::class);
    }

    expect($unit->fresh()->status)->toBe($status);

    $discarded = app(DiscardBloodUnitAction::class)->handle($unit, $staff, '  Dropped on the floor.  ');
    $entry = $discarded->timeline()->where('action', BloodUnitAction::Discarded)->first();

    expect($discarded->status)->toBe(BloodUnitStatus::Discarded)
        ->and($entry->notes)->toBe('Dropped on the floor.');
})->with([BloodUnitStatus::Processing, BloodUnitStatus::Quarantined, BloodUnitStatus::Stored]);

it('lets the reason be left out only when the unit is already awaiting discard (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::ToDiscard);

    expect(app(DiscardBloodUnitAction::class)->handle($unit, $staff)->status)->toBe(BloodUnitStatus::Discarded);
});

it('refuses to discard a stored unit reserved for a transfer until it is released from its batch (R4.2.8, R4.2.10)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['destination_bsf_id' => T::unverifiedFacility()->bsf_id]);

    expect(fn () => app(DiscardBloodUnitAction::class)->handle($unit, $staff, 'Contaminated.'))
        ->toThrow(ValidationException::class);

    $unit->update(['batch_id' => null]);

    expect(app(DiscardBloodUnitAction::class)->handle($unit->fresh(), $staff, 'Contaminated.')->status)->toBe(BloodUnitStatus::Discarded);
});

it('releases the request slot of a discarded unit (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
    ]);

    $discarded = app(DiscardBloodUnitAction::class)->handle($unit, $staff, 'Contaminated.');

    expect($discarded->request_unit_id)->toBeNull()
        ->and($discarded->request_id)->toBeNull()
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses a second confirmation once the unit is already discarded', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::ToDiscard);

    $discarded = app(DiscardBloodUnitAction::class)->handle($unit, $staff);

    expect(fn () => app(DiscardBloodUnitAction::class)->handle($discarded, $staff))
        ->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('lets any active staff account at the holding facility confirm disposal', function (): void {
    // R4.2.8 puts no role restriction on the confirmation.
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank, 'STAFF');
    $unit = T::unit($bank, $staff, BloodUnitStatus::ToDiscard);

    expect(app(DiscardBloodUnitAction::class)->handle($unit, $staff)->status)
        ->toBe(BloodUnitStatus::Discarded);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses a confirmation from a facility that does not hold the unit', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::ToDiscard);

    $otherBank = T::facility('Other Blood Bank');
    $outsider = T::staff(T::user(T::profile()), $otherBank);

    expect(fn () => app(DiscardBloodUnitAction::class)->handle($unit, $outsider))
        ->toThrow(AuthorizationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('refuses a confirmation against a stale version', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::ToDiscard);

    expect(fn () => app(DiscardBloodUnitAction::class)->handle($unit, $staff, null, $unit->version + 3))
        ->toThrow(ValidationException::class);
});

it('takes the open slots of an unverified facility\'s request with a unit being processed for it (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $request = T::request($bank, $staff, forUnverifiedFacility: T::unverifiedFacility());
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::Pending->value);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Processing, ['request_id' => $request->getKey()]);

    app(DiscardBloodUnitAction::class)->handle($unit, $staff, 'Bag burst in the centrifuge.');

    expect($slot->fresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($request->fresh()->status->value)->toBe('CANCELLED');
});

it('records a discarded unit\'s slot release the same way for either kind of request (R4.2.8)', function (bool $unverified): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $request = T::request($bank, $staff, forUnverifiedFacility: $unverified ? T::unverifiedFacility() : null);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::ScreeningUnit->value);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Quarantined, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
    ]);

    app(DiscardBloodUnitAction::class)->handle($unit, $staff, 'Bag burst.');

    expect($slot->fresh()->status)->toBe($unverified ? RequestUnitStatus::Cancelled : RequestUnitStatus::Pending)
        ->and($slot->fresh()->timeline()->latest('id')->first()->action)->toBe(RequestUnitAction::UnitRejected);
})->with(['a standard request' => [false], 'an unverified facility\'s request' => [true]]);
