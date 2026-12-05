<?php

use App\Actions\AliquotUnitAction;
use App\Actions\DiscardBloodUnitAction;
use App\Actions\EarmarkRequestUnitAction;
use App\Actions\IssueBloodUnitAction;
use App\Actions\RecordCrossmatchResultAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodUnit;
use App\Services\BloodUnits\BloodUnitExpiry;
use App\Services\InventoryAvailability;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.8 — the expiry timer.
|
| Every non-terminal unit past its expiration becomes TO_DISCARD. TO_DISCARD is
| explicitly not terminal: the unit waits there for staff to confirm physical
| disposal, which is what DISCARDED records.
*/

beforeEach(function (): void {
    T::seedReferenceData();
});

it('moves an expired non-terminal unit to discard as a system event', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->subDay()]);

    $this->artisan('blood-units:expire')->assertSuccessful();

    $unit->refresh();
    $row = $unit->timeline()->latest('id')->first();

    expect($unit->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($row->action)->toBe(BloodUnitAction::Expired)
        // A null recorded_by is what marks the row system-triggered.
        ->and($row->recorded_by)->toBeNull();
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('leaves a unit that has not expired alone', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->addDay()]);

    $this->artisan('blood-units:expire')->assertSuccessful();

    expect($unit->refresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->timeline()->count())->toBe(0);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('does not touch a unit in a terminal status even when it is past expiration', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    foreach ([BloodUnitStatus::Discarded, BloodUnitStatus::ProcessedToComponent] as $status) {
        $unit = T::unit($bank, $staff, $status, ['expiration' => now()->subDay()]);

        $this->artisan('blood-units:expire')->assertSuccessful();

        expect($unit->refresh()->status)->toBe($status);
    }
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('does not re-conclude a unit it already expired', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->subDay()]);

    $this->artisan('blood-units:expire')->assertSuccessful();
    $this->artisan('blood-units:expire')->assertSuccessful();

    expect($unit->refresh()->timeline()->where('action', BloodUnitAction::Expired)->count())->toBe(1);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('still allows a staff disposal confirmation after the timer fires', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->subDay()]);

    $this->artisan('blood-units:expire')->assertSuccessful();

    // TO_DISCARD is not terminal, so the unit waits there for the disposal.
    expect($unit->refresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($unit->timeline()->where('action', BloodUnitAction::Expired)->count())->toBe(1);

    app(DiscardBloodUnitAction::class)->handle($unit->refresh(), $staff);

    expect($unit->refresh()->status)->toBe(BloodUnitStatus::Discarded);
});

it('leaves a unit already awaiting discard alone, so the sweep stays short (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::ToDiscard, ['expiration' => now()->subDay()]);

    $this->artisan('blood-units:expire')->assertSuccessful();

    expect($unit->refresh()->timeline()->count())->toBe(0);
});

it('settles every expired unit even when there are more than one page of them (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    // The sweep pages by 200; 450 forces three pages, and settling a unit takes
    // it out of the query it came from.
    foreach (range(1, 450) as $_) {
        T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->subHour()]);
    }

    $this->artisan('blood-units:expire')->assertSuccessful();

    expect(BloodUnit::query()->where('status', BloodUnitStatus::Stored->value)->count())->toBe(0)
        ->and(BloodUnit::query()->where('status', BloodUnitStatus::ToDiscard->value)->count())->toBe(450);
});

it('only warns about a unit that expires later today, and never touches it (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $expiry = app(BloodUnitExpiry::class);

    Carbon::setTestNow(Carbon::create(2026, 10, 12, 9, 0, 0));
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => Carbon::create(2026, 10, 12, 16, 30, 0)]);

    expect($expiry->expiresToday($unit))->toBeTrue()
        ->and($expiry->isPastDue($unit))->toBeFalse()
        ->and($unit->expiryNotice())->toBe('Expires today at 4:30 PM');

    $this->artisan('blood-units:expire')->assertSuccessful();
    expect($unit->refresh()->status)->toBe(BloodUnitStatus::Stored);

    Carbon::setTestNow(Carbon::create(2026, 10, 12, 17, 0, 0));
    expect($expiry->isPastDue($unit))->toBeTrue()
        ->and($unit->expiryNotice())->toBe('Expired');

    Carbon::setTestNow();
});

it('notes a unit\'s coming expiry by minutes, then today or tomorrow, and colours the whole 48 hours (R4.2.8, B98)', function (string $expiration, ?string $note, ?string $color): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    Carbon::setTestNow(Carbon::create(2026, 10, 12, 9, 0, 0));
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => Carbon::parse($expiration)]);

    expect($unit->expiryNotice())->toBe($note)
        ->and($unit->expiryColor())->toBe($color);

    Carbon::setTestNow();
})->with([
    'under an hour' => ['2026-10-12 09:40', 'Expires in 40 min', 'warning'],
    'later today' => ['2026-10-12 16:30', 'Expires today at 4:30 PM', 'warning'],
    'tomorrow' => ['2026-10-13 08:00', 'Expires tomorrow at 8:00 AM', 'warning'],
    'the day after, still inside 48 hours' => ['2026-10-14 08:59', null, 'warning'],
    'just past 48 hours' => ['2026-10-14 09:01', null, null],
    'already expired' => ['2026-10-12 08:59', 'Expired', 'danger'],
]);

it('names the donation unit in the note of a component that is lost with it, and its own expiry otherwise (R4.2.4, R4.2.8, B98)', function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 12, 9, 0, 0));

    // The donation's whole-blood unit expires tomorrow, long before the plasma's own date.
    [, $waiting] = waitingDonation($this, Carbon::create(2026, 10, 13, 16, 54, 0));
    // Platelets that run out first by their own date.
    [, $platelets] = waitingDonation($this, now()->addDays(20), now()->addHours(10), 'PLATELETS');

    expect($waiting->expiryNotice())->toBe('Donation unit expires tomorrow at 4:54 PM')
        ->and($platelets->expiryNotice())->toBe('Expires today at 7:00 PM');

    Carbon::setTestNow();
});

it('says nothing of expiry for a unit the clock does not reach (R4.2.8, B98)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    $issued = T::unit($bank, $staff, BloodUnitStatus::Issued, ['expiration' => now()->addHours(3)]);

    expect($issued->expiryNotice())->toBeNull()
        ->and($issued->expiryColor())->toBeNull()
        ->and($issued->expiresSoon())->toBeFalse();
});

it('settles a past-due unit the moment something meets it, and refuses to use it (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->subMinute()]);

    // Nothing has swept it yet: it still reads STORED.
    expect($unit->status)->toBe(BloodUnitStatus::Stored);

    expect(fn () => app(EarmarkRequestUnitAction::class)->handle($slot, $unit->getKey(), $bank, $staff))
        ->toThrow(ValidationException::class);

    // The refusal did not roll the settle back.
    expect($unit->refresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($unit->timeline()->where('action', BloodUnitAction::Expired)->count())->toBe(1)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('refuses issuing, reserving, dispatching, aliquoting and crossmatching an expired unit (R4.2.8)', function (string $use): void {
    $bank = T::facility('Ormoc Blood Bank');
    $other = T::facility('Other Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $request = T::request($bank, $staff);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->subMinute(), 'destination_bsf_id' => $other->bsf_id]);

    $attempt = match ($use) {
        'issue' => fn () => app(IssueBloodUnitAction::class)->handle($unit, $staff, emergencyCrossmatchSkip: true),
        'reserve' => fn () => T::setAside($unit, $other, $staff),
        'dispatch' => fn () => app(TransferBloodUnitAction::class)->dispatch($unit, $staff),
        'aliquot' => fn () => app(AliquotUnitAction::class)->handle($unit, ['max_approx_volume_ml' => 100, 'current_approx_volume_ml' => 100], $staff),
        'crossmatch' => fn () => app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff),
    };

    expect($attempt)->toThrow(ValidationException::class);
    expect($unit->refresh()->status)->toBe(BloodUnitStatus::ToDiscard);
})->with(['issue', 'reserve', 'dispatch', 'aliquot', 'crossmatch']);

it('releases the slot of a linked expired unit when its request is opened (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
        'expiration' => now()->subMinute(),
    ]);

    app(BloodUnitExpiry::class)->settleLinkedTo($request);

    expect($unit->refresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($unit->request_unit_id)->toBeNull()
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Pending);
});

it('leaves an expired unit out of the available stock before it is settled (R4.2.8, R5.4)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    T::unit($bank, $staff, BloodUnitStatus::Stored);
    T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->subMinute()]);

    expect(app(InventoryAvailability::class)->countForCombination($bank->getKey(), 'O', 'POSITIVE', 'WHOLE_BLOOD'))->toBe(1);
});

it('dates the expired entry at the unit\'s actual expiration, not when it was noticed (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $expiration = now()->subHours(5)->startOfMinute();
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => $expiration]);

    $this->artisan('blood-units:expire')->assertSuccessful();

    $entry = $unit->refresh()->timeline()->where('action', BloodUnitAction::Expired)->sole();

    expect($entry->occured_at->equalTo($expiration))->toBeTrue()
        ->and($entry->recorded_by)->toBeNull();
});

it('never writes a second expired entry, even after a correction voided the first (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->subHour()]);

    $this->artisan('blood-units:expire')->assertSuccessful();

    $unit->timeline()->where('action', BloodUnitAction::Expired)->update(['voided_at' => now(), 'voided_by' => $staff->getKey()]);
    $unit->update(['status' => BloodUnitStatus::Stored]);

    $this->artisan('blood-units:expire')->assertSuccessful();

    expect($unit->timeline()->where('action', BloodUnitAction::Expired)->count())->toBe(1)
        // Still past its date, so it is still refused for use.
        ->and(fn () => app(BloodUnitExpiry::class)->assertUsable($unit->refresh()))->toThrow(ValidationException::class);
});

it('moves updated_at but not updated_by on a system settle (R4.2.8)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, ['expiration' => now()->subHour(), 'updated_at' => now()->subDays(2)]);

    $this->artisan('blood-units:expire')->assertSuccessful();

    expect($unit->refresh()->updated_at->isToday())->toBeTrue()
        ->and($unit->updated_by)->toBe($staff->getKey());
});

/*
| R4.2.4, R4.2.8, B79: a donation's screening result is due before its whole-blood (root) unit expires. A component
| still waiting for it is held for discard at that moment, whatever its own expiration; its own earlier expiry still applies.
*/

/** A processed donation: an expired or unexpired whole-blood root, and a quarantined fresh frozen plasma unit that outlives it. */
function waitingDonation(object $test, Carbon $rootExpiration, ?Carbon $componentExpiration = null, string $component = 'FRESH_FROZEN_PLASMA'): array
{
    $bank = T::facility('Donation Bank '.fake()->unique()->numberBetween(1, 99999));
    $staff = T::staff(T::user(T::profile()), $bank);
    $root = T::unit($bank, $staff, BloodUnitStatus::ProcessedToComponent, ['expiration' => $rootExpiration]);
    $waiting = T::unit($bank, $staff, BloodUnitStatus::Quarantined, [
        'root_id' => $root->serial_number,
        'parent_id' => $root->serial_number,
        'expiration' => $componentExpiration ?? now()->addDays(300),
    ], $component);

    return [$root, $waiting, $bank, $staff];
}

it('holds a quarantined component for discard once its donation\'s whole-blood unit has expired, though its own expiration is later (R4.2.4, B79)', function (): void {
    [$root, $waiting, $bank, $staff] = waitingDonation($this, now()->subDays(2));
    // A sibling whose result was recorded keeps its own, later expiry.
    $stored = T::unit($bank, $staff, BloodUnitStatus::Stored, ['root_id' => $root->serial_number, 'parent_id' => $root->serial_number, 'expiration' => now()->addDays(300)], 'FRESH_FROZEN_PLASMA');

    $this->artisan('blood-units:expire')->assertSuccessful();

    $entry = $waiting->refresh()->timeline()->where('action', BloodUnitAction::Expired)->sole();

    expect($waiting->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($entry->description)->toContain('no screening result')
        ->and($entry->occured_at->equalTo($root->expiration))->toBeTrue()
        ->and($stored->refresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('leaves a quarantined component alone while its donation\'s whole-blood unit has not expired (R4.2.4, B79)', function (): void {
    [, $waiting] = waitingDonation($this, now()->addDays(5));

    $this->artisan('blood-units:expire')->assertSuccessful();

    expect($waiting->refresh()->status)->toBe(BloodUnitStatus::Quarantined)
        ->and($waiting->timeline()->count())->toBe(0);
});

it('still holds a quarantined component for discard at its own earlier expiry, with the usual wording (R4.2.8, B79)', function (): void {
    [, $waiting] = waitingDonation($this, now()->addDays(10), now()->subHour(), 'PLATELETS');

    $this->artisan('blood-units:expire')->assertSuccessful();

    $entry = $waiting->refresh()->timeline()->where('action', BloodUnitAction::Expired)->sole();

    expect($waiting->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($entry->description)->toBe('Past its expiration date; held for discard.');
});
