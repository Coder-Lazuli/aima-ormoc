<?php

use App\Actions\IssueBloodUnitAction;
use App\Actions\RecordCrossmatchResultAction;
use App\Actions\RecordReturnedUnopenedAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Models\Audit;
use App\Models\BloodRequest;
use App\Models\BloodRequestUnit;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.6 — issuance, and the 30-minute return window.
|
| Every issuance in this system requires a request behind it, with no
| exception, so the gate is two-sided: a linked slot AND a passed crossmatch
| for that (unit, request) pairing. The window is timed off the ISSUED row's
| `occured_at` and nothing else, and the unit that never came back is resolved
| by the system rather than by a person.
*/

beforeEach(function (): void {
    T::seedReferenceData();
});

/**
 * A STORED unit already linked to a request slot, with a passed crossmatch on
 * file for that pairing — the only state from which issuance is legal.
 *
 * @return array{0: BsfVerified, 1: BsfStaffAccount, 2: BloodRequest, 3: BloodRequestUnit, 4: BloodUnit}
 */
function issuable(array $overrides = []): array
{
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD', RequestUnitStatus::OnSite->value);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
        ...$overrides,
    ]);

    app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff);

    return [$bank, $staff, $request, $slot, $unit];
}

it('issues a linked, crossmatched unit and moves its slot to ISSUED', function (): void {
    [$bank, $staff, $request, $slot, $unit] = issuable();

    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    $unit->refresh();

    expect($unit->status)->toBe(BloodUnitStatus::Issued)
        ->and($unit->timeline()->pluck('action')->all())->toContain(BloodUnitAction::Issued)
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::Issued)
        // One slot, issued, and no PENDING slot left: the request is DONE.
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Done);
});

it('refuses to issue a unit that is not linked to a request slot', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored);

    // General inventory: there is no path to issue a unit with no formal
    // request behind it, emergency or not.
    expect(fn () => app(IssueBloodUnitAction::class)->handle($unit, $staff, emergencyCrossmatchSkip: true))
        ->toThrow(ValidationException::class);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('refuses to issue a unit with no passed crossmatch for that request', function (): void {
    [$bank, $staff, $request, $slot, $unit] = issuable();

    $unit->timeline()->delete();

    expect(fn () => app(IssueBloodUnitAction::class)->handle($unit, $staff))
        ->toThrow(ValidationException::class);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::OnSite);
});

it('refuses a pass on file that belongs to a different patient', function (): void {
    [$bank, $staff, $request, $slot, $unit] = issuable();

    // A pass for another patient says nothing about this one.
    $other = T::request($bank, $staff);
    $unit->timeline()->update(['request_id' => $other->getKey(), 'patient_id' => $other->patient_id]);

    expect(fn () => app(IssueBloodUnitAction::class)->handle($unit, $staff))
        ->toThrow(ValidationException::class);
});

it('accepts a pass recorded for another request of the same patient (R4.2.5)', function (): void {
    [$bank, $staff, $request, $slot, $unit] = issuable();

    // The patient's pass counts for every request of theirs.
    $unit->timeline()->update(['request_id' => T::request($bank, $staff, patientId: $request->patient_id)->getKey()]);

    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Issued);
});

it('refuses to issue a unit the acting facility does not hold', function (): void {
    [, $staff, , , $unit] = issuable();

    $intruder = T::staff(T::user(T::profile()), T::facility('Other Blood Bank'));

    expect(fn () => app(IssueBloodUnitAction::class)->handle($unit, $intruder))
        ->toThrow(AuthorizationException::class);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('writes no audit entry for an issuance', function (): void {
    [, $staff, , , $unit] = issuable();

    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    // R4.2 is a dedicated domain log, kept out of `audits` by design.
    expect(Audit::query()->count())->toBe(0);
});

it('returns a unit to storage within the window and reverts its slot to ON_SITE', function (): void {
    [$bank, $staff, $request, $slot, $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    app(RecordReturnedUnopenedAction::class)->handle($unit, $staff);

    $unit->refresh();

    expect($unit->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->timeline()->pluck('action')->all())->toContain(BloodUnitAction::ReturnedUnopened)
        // R5.2: the reversion applies the same way live or backdated.
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite)
        // R5.1: DONE is not a hard terminal state.
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::UnitsOnSite);
});

it('refuses a return recorded outside the thirty-minute window', function (): void {
    [$bank, $staff, , , $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    $issuedAt = $unit->refresh()->timeline()->where('action', BloodUnitAction::Issued)->value('occured_at');

    expect(fn () => app(RecordReturnedUnopenedAction::class)->handle(
        $unit,
        $staff,
        occurredAt: Carbon::parse($issuedAt)->addMinutes(31),
    ))->toThrow(ValidationException::class);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Issued);
});

it('refuses a return stated in the future, even inside the window (R4.2.6)', function (): void {
    [, $staff, , , $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    expect(fn () => app(RecordReturnedUnopenedAction::class)->handle($unit, $staff, occurredAt: now()->addMinutes(10)))
        ->toThrow(ValidationException::class, 'That time is in the future.');

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Issued);
});

it('resolves a lapsed window to ISSUED_UNRETURNED without a timeline row', function (): void {
    [, $staff, , , $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    $before = $unit->refresh()->timeline()->count();
    $updatedBy = $unit->updated_by;

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('blood-units:resolve-issuance')->assertSuccessful();

    $unit->refresh();

    // v13's consolidated table leaves the lapse's action cell unnamed, so the
    // resolution is a status and nothing else - which is also the only thing
    // the schema can store, blood_unit_timeline.action having no such value.
    expect($unit->status)->toBe(BloodUnitStatus::IssuedUnreturned)
        ->and($unit->timeline()->count())->toBe($before)
        // System-triggered, so no member of staff is credited with it.
        ->and($unit->updated_by)->toBe($updatedBy)
        ->and($unit->version)->toBeGreaterThan(1);
});

it('times the window from the issuance moment, not the row insert time', function (): void {
    [, $staff, , , $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    // Inserted now, but it actually left storage an hour ago — the window is
    // already spent, so `occured_at` is the only input that can say so.
    $issued = $unit->refresh()->timeline()->where('action', BloodUnitAction::Issued)->first();
    $issued->update(['occured_at' => now()->subHour(), 'created_at' => now()]);

    $this->artisan('blood-units:resolve-issuance')->assertSuccessful();

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::IssuedUnreturned);
});

it('leaves a unit alone once its return is already recorded', function (): void {
    [, $staff, , , $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);
    app(RecordReturnedUnopenedAction::class)->handle($unit, $staff);

    $rows = $unit->refresh()->timeline()->count();

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('blood-units:resolve-issuance')->assertSuccessful();

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($unit->timeline()->count())->toBe($rows);
});

it('corrects a lapsed unit back to storage, placing the return where it happened', function (): void {
    [, $staff, , $slot, $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('blood-units:resolve-issuance')->assertSuccessful();

    $issuedAt = $unit->refresh()->timeline()
        ->where('action', BloodUnitAction::Issued)
        ->value('occured_at');

    $this->travelTo(now()->addDays(3));
    app(RecordReturnedUnopenedAction::class)->handle(
        $unit,
        $staff,
        occurredAt: Carbon::parse($issuedAt)->addMinutes(20),
    );

    $unit->refresh();
    $returned = $unit->timeline()->where('action', BloodUnitAction::ReturnedUnopened)->sole();

    // Available indefinitely - the only thing that would ever lock it is a
    // confirmed DISCARDED, which nothing here represents. The lapse itself
    // wrote no row, so overwriting the status is the whole correction; the
    // return is what the recompute then lands on, ordered by occured_at.
    expect($unit->status)->toBe(BloodUnitStatus::Stored)
        ->and($returned->isVoided())->toBeFalse()
        ->and($returned->occured_at->toDateTimeString())->toBe(Carbon::parse($issuedAt)->addMinutes(20)->toDateTimeString())
        ->and($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite);
});

it('places the slot row derived from a backdated return at the return moment', function (): void {
    // R7.5-05: the slot reversion is a consequence of the return, so its own
    // request_unit_timeline row belongs at the moment the return happened, not
    // the moment it was finally typed into the record. Without that, the
    // unified domain log reads as though the slot moved days after the unit did.
    [, $staff, , $slot, $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('blood-units:resolve-issuance')->assertSuccessful();

    $issuedAt = $unit->refresh()->timeline()
        ->where('action', BloodUnitAction::Issued)
        ->value('occured_at');

    $returnedAt = Carbon::parse($issuedAt)->addMinutes(20);

    // Typed three days later; it happened inside the window.
    $this->travelTo(now()->addDays(3));
    app(RecordReturnedUnopenedAction::class)->handle($unit, $staff, occurredAt: $returnedAt);

    $row = $slot->refresh()->timeline()->where('action', RequestUnitAction::MarkedOnSite)->sole();

    expect($row->occured_at->toDateTimeString())->toBe($returnedAt->toDateTimeString())
        ->and($row->created_at->toDateTimeString())->not->toBe($returnedAt->toDateTimeString());
});

it('refuses a correction whose moment falls outside the original window', function (): void {
    [, $staff, , , $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('blood-units:resolve-issuance')->assertSuccessful();

    $issuedAt = $unit->refresh()->timeline()
        ->where('action', BloodUnitAction::Issued)
        ->value('occured_at');

    expect(fn () => app(RecordReturnedUnopenedAction::class)->handle(
        $unit,
        $staff,
        occurredAt: Carbon::parse($issuedAt)->addMinutes(45),
    ))->toThrow(ValidationException::class);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::IssuedUnreturned);
});

it('refuses a return stated after the unit had expired, and sends one stated before it straight to discard (R4.2.6)', function (string $returnedAfterIssue, bool $allowed): void {
    [, $staff, , $slot, $unit] = issuable();
    app(IssueBloodUnitAction::class)->handle($unit, $staff);

    $issuedAt = Carbon::parse($unit->refresh()->timeline()->where('action', BloodUnitAction::Issued)->value('occured_at'));
    $expiration = $issuedAt->copy()->addMinutes(15);

    // The unit expires 15 minutes after it left storage, while the window is still open.
    $unit->update(['expiration' => $expiration]);

    $this->travelTo(now()->addMinutes(31));
    $this->artisan('blood-units:resolve-issuance')->assertSuccessful();

    $attempt = fn () => app(RecordReturnedUnopenedAction::class)->handle($unit->fresh(), $staff, occurredAt: $issuedAt->copy()->addMinutes((int) $returnedAfterIssue));

    if (! $allowed) {
        expect($attempt)->toThrow(ValidationException::class, 'had expired');

        expect($unit->fresh()->status)->toBe(BloodUnitStatus::IssuedUnreturned);

        return;
    }

    $attempt();

    // It came back in time, and is recorded after it expired: back in storage only as far as the record goes,
    // then held for discard, the Expired entry dated at the expiration and after the return.
    $returned = $unit->fresh()->timeline()->where('action', BloodUnitAction::ReturnedUnopened)->sole();
    $expired = $unit->timeline()->where('action', BloodUnitAction::Expired)->sole();

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($returned->occured_at->lt($expired->occured_at))->toBeTrue()
        ->and($expired->occured_at->equalTo($expiration))->toBeTrue()
        // The slot is released with it, back to pending, and the unit is no longer linked.
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($unit->fresh()->request_unit_id)->toBeNull();
})->with([
    'returned before it expired' => ['10', true],
    'returned after it expired' => ['20', false],
]);

it('refuses a return for a unit that is already held for discard, backdated or not (R4.2.6)', function (): void {
    [, $staff, , , $unit] = issuable();

    // Past its expiration too, as a unit held for discard usually is: the refusal still names the status.
    $unit->update(['status' => BloodUnitStatus::ToDiscard, 'expiration' => now()->subDay()]);

    foreach ([null, now()->subMinutes(10)] as $when) {
        expect(fn () => app(RecordReturnedUnopenedAction::class)->handle($unit->fresh(), $staff, occurredAt: $when))
            ->toThrow(ValidationException::class, 'cannot be recorded as returned unopened');
    }

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($unit->timeline()->where('action', BloodUnitAction::ReturnedUnopened)->exists())->toBeFalse();
});

it('refuses to issue until the slot is on site, even as an emergency skip (R4.2.6)', function (): void {
    [$bank, $staff, $request, $slot, $unit] = issuable();
    $slot->update(['status' => RequestUnitStatus::ReadyForPickup]);

    // The emergency skip replaces the crossmatch only, never the transit steps.
    expect(fn () => app(IssueBloodUnitAction::class)->handle($unit, $staff, emergencyCrossmatchSkip: true))
        ->toThrow(ValidationException::class);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('needs a passed crossmatch for every component, or the emergency skip, and says when it was skipped (R4.2.5, R4.2.6)', function (string $component, string $path): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, $component, RequestUnitStatus::OnSite->value);
    $unit = T::unit($bank, $staff, BloodUnitStatus::Stored, [
        'request_id' => $request->getKey(),
        'request_unit_id' => $slot->getKey(),
    ], $component);

    if ($path === 'none') {
        expect(fn () => app(IssueBloodUnitAction::class)->handle($unit, $staff))->toThrow(ValidationException::class);
        expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored);

        return;
    }

    if ($path === 'pass') {
        app(RecordCrossmatchResultAction::class)->handle($unit, $request->patient_id, 'PASSED', $staff);
    }

    app(IssueBloodUnitAction::class)->handle($unit, $staff, emergencyCrossmatchSkip: $path === 'skip');

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Issued);

    $said = str_contains((string) $unit->timeline()->where('action', BloodUnitAction::Issued)->value('description'), 'without a passed crossmatch');

    expect($said)->toBe($path === 'skip');
})->with([
    'whole blood' => 'WHOLE_BLOOD',
    'packed red cells' => 'PACKED_RBC',
    'platelets' => 'PLATELETS',
    'fresh frozen plasma' => 'FRESH_FROZEN_PLASMA',
])->with([
    'refused without one' => 'none',
    'issued with a pass' => 'pass',
    'issued as an emergency skip' => 'skip',
]);
