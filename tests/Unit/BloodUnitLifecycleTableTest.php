<?php

use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Services\BloodUnits\BloodUnitLifecycleService;
use App\Services\BloodUnits\BloodUnitTimelineCorrection;

/**
 * R4.2's consolidated action/status reference table, verified row by row.
 * The table is pure derivation with no dependencies, so it is exercised here
 * without booting the container.
 */
beforeEach(function (): void {
    $this->lifecycle = new BloodUnitLifecycleService;
});

it('treats only PROCESSED_TO_COMPONENT and DISCARDED as terminal', function (): void {
    expect(BloodUnitStatus::ProcessedToComponent->isTerminal())->toBeTrue()
        ->and(BloodUnitStatus::Discarded->isTerminal())->toBeTrue();

    // R4.2 footnote: "not terminal despite appearances".
    expect(BloodUnitStatus::ToDiscard->isTerminal())->toBeFalse()
        ->and(BloodUnitStatus::TransferredOutOfSystem->isTerminal())->toBeFalse()
        // "terminal in normal operation, but correctable indefinitely".
        ->and(BloodUnitStatus::IssuedUnreturned->isTerminal())->toBeFalse()
        ->and(BloodUnitStatus::Stored->isTerminal())->toBeFalse()
        ->and(BloodUnitStatus::Issued->isTerminal())->toBeFalse();
});

it('walks every row of the consolidated table', function (): void {
    $derive = fn (BloodUnitAction $action, BloodUnitStatus $from): ?BloodUnitStatus => $this->lifecycle
        ->nextStatus($action, $from);

    // COLLECTED -> PROCESSING (staff decision) -> PROCESSED_TO_COMPONENT (terminal).
    expect($derive(BloodUnitAction::ProcessedToComponent, BloodUnitStatus::Processing))
        ->toBe(BloodUnitStatus::ProcessedToComponent);

    // A terminal root still takes its traceability-only screening row, unmoved.
    expect($derive(BloodUnitAction::PassedScreening, BloodUnitStatus::ProcessedToComponent))
        ->toBe(BloodUnitStatus::ProcessedToComponent)
        ->and($derive(BloodUnitAction::FailedScreening, BloodUnitStatus::ProcessedToComponent))
        ->toBe(BloodUnitStatus::ProcessedToComponent);

    // COLLECTED -> QUARANTINED -> PASSED_SCREENING -> STORED.
    expect($derive(BloodUnitAction::PassedScreening, BloodUnitStatus::Quarantined))
        ->toBe(BloodUnitStatus::Stored);

    // QUARANTINED -> FAILED_SCREENING -> TO_DISCARD (all descendants).
    expect($derive(BloodUnitAction::FailedScreening, BloodUnitStatus::Quarantined))
        ->toBe(BloodUnitStatus::ToDiscard);

    // A produced child is created already awaiting the shared result.
    expect($derive(BloodUnitAction::ProcessedFromWholeBlood, BloodUnitStatus::Processing))
        ->toBe(BloodUnitStatus::Quarantined);

    // "STORED-source rows take no screening action."
    expect($derive(BloodUnitAction::PassedScreening, BloodUnitStatus::Stored))->toBeNull()
        ->and($derive(BloodUnitAction::FailedScreening, BloodUnitStatus::Stored))->toBeNull();

    // ALIQUOTED leaves the parent untouched, and only a stored (screened) unit is split; the child starts stored.
    expect($derive(BloodUnitAction::Aliquoted, BloodUnitStatus::Quarantined))->toBeNull()
        ->and($derive(BloodUnitAction::Aliquoted, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::Stored)
        ->and($derive(BloodUnitAction::AliquotedFromParent, BloodUnitStatus::Quarantined))->toBeNull()
        ->and($derive(BloodUnitAction::AliquotedFromParent, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::Stored);

    // Crossmatching never moves a unit.
    expect($derive(BloodUnitAction::PassedCrossmatching, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::Stored)
        ->and($derive(BloodUnitAction::FailedCrossmatching, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::Stored);

    // Issuance and the return window. The lapse itself carries no action -
    // see the dedicated test below.
    expect($derive(BloodUnitAction::Issued, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::Issued)
        ->and($derive(BloodUnitAction::ReturnedUnopened, BloodUnitStatus::Issued))->toBe(BloodUnitStatus::Stored);

    // Reserving a destination is an event, never a status change.
    expect($derive(BloodUnitAction::Reserved, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::Stored)
        ->and($derive(BloodUnitAction::ReservationCleared, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::Stored);

    // Courier handoff, and both ways a unit comes back to STORED.
    expect($derive(BloodUnitAction::Transferred, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::InTransit)
        ->and($derive(BloodUnitAction::Stored, BloodUnitStatus::InTransit))->toBe(BloodUnitStatus::Stored)
        ->and($derive(BloodUnitAction::Stored, BloodUnitStatus::TransferredOutOfSystem))->toBe(BloodUnitStatus::Stored);

    // Expiry reaches every non-terminal status; TO_DISCARD is not terminal.
    expect($derive(BloodUnitAction::Expired, BloodUnitStatus::Quarantined))->toBe(BloodUnitStatus::ToDiscard)
        ->and($derive(BloodUnitAction::Expired, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::ToDiscard)
        ->and($derive(BloodUnitAction::Expired, BloodUnitStatus::ToDiscard))->toBe(BloodUnitStatus::ToDiscard);

    // TO_DISCARD is not terminal; DISCARDED is. A unit in hand can be discarded before it gets there; a
    // closed one (issued, processed) and one handed over cannot.
    expect($derive(BloodUnitAction::Discarded, BloodUnitStatus::ToDiscard))->toBe(BloodUnitStatus::Discarded)
        ->and($derive(BloodUnitAction::Discarded, BloodUnitStatus::Stored))->toBe(BloodUnitStatus::Discarded)
        ->and($derive(BloodUnitAction::Discarded, BloodUnitStatus::Quarantined))->toBe(BloodUnitStatus::Discarded)
        ->and($derive(BloodUnitAction::Discarded, BloodUnitStatus::Processing))->toBe(BloodUnitStatus::Discarded)
        ->and($derive(BloodUnitAction::Discarded, BloodUnitStatus::Issued))->toBeNull()
        ->and($derive(BloodUnitAction::Discarded, BloodUnitStatus::ProcessedToComponent))->toBeNull()
        ->and($derive(BloodUnitAction::Discarded, BloodUnitStatus::InTransit))->toBeNull();
});

it('refuses every event against a terminal status', function (): void {
    foreach ([BloodUnitStatus::ProcessedToComponent, BloodUnitStatus::Discarded] as $terminal) {
        foreach (BloodUnitAction::cases() as $action) {
            if ($action === BloodUnitAction::PassedScreening || $action === BloodUnitAction::FailedScreening) {
                // The one documented exception: a terminal root still records
                // the shared result for per-unit traceability, without moving.
                continue;
            }

            expect($this->lifecycle->nextStatus($action, $terminal))->toBeNull();
        }
    }
});

it('treats ADDED as a unit creation rather than a transition', function (): void {
    // R4.2.9: the consolidated table has no ADDED row, because the action is
    // the unit's creation rather than a move between two states - the row is
    // minted already STORED (or already TO_DISCARD), exactly as COLLECTED is.
    // So it is legal from no status at all, and can never surface as an
    // available action on a unit that already exists.
    foreach (BloodUnitStatus::cases() as $status) {
        expect($this->lifecycle->nextStatus(BloodUnitAction::Added, $status))->toBeNull();
    }

    expect($this->lifecycle->availableActions(BloodUnitStatus::Stored))
        ->not->toContain(BloodUnitAction::Added);
});

it('treats the return-window lapse as a status, not an event', function (): void {
    // v13's consolidated table gives the lapse a row but leaves its *action*
    // cell unnamed - every other row names its action, and ISSUED_UNRETURNED
    // appears in the status column instead. So no action can produce it, and
    // ResolveIssuedReturnWindows writes the status straight to the unit.
    //
    // Asserted as a property of the whole value set rather than as one
    // negative case, so re-adding a case for it fails here immediately instead
    // of failing later as a rejected insert on whichever driver runs the suite.
    $derives = array_filter(
        BloodUnitAction::cases(),
        fn (BloodUnitAction $action): bool => collect(BloodUnitStatus::cases())
            ->contains(fn (BloodUnitStatus $status): bool => $this->lifecycle->nextStatus($action, $status) === BloodUnitStatus::IssuedUnreturned),
    );

    expect($derives)->toBeEmpty();

    // What the lapse *does* leave open: the unit is not terminal (v13: "correctable
    // indefinitely"), so the expiry timer still reaches it - and expiry is the
    // only thing it leaves open, since the return is recorded against the
    // request slot rather than the unit.
    expect(BloodUnitStatus::IssuedUnreturned->isTerminal())->toBeFalse()
        ->and($this->lifecycle->availableActions(BloodUnitStatus::IssuedUnreturned))
        ->toEqual([BloodUnitAction::Expired]);

    // While the unit is still inside its window, a staff-recorded return is
    // offered alongside the expiry timer - but the lapse itself never is, which
    // is the same fact stated from the other side of the transition.
    expect($this->lifecycle->availableActions(BloodUnitStatus::Issued))
        ->toEqual([BloodUnitAction::ReturnedUnopened, BloodUnitAction::Expired]);
});

it('refuses to process a unit that was not processed at collection', function (): void {
    // R4.2.1: the collection decision is final - a QUARANTINED unit can never
    // later be processed into components.
    expect($this->lifecycle->nextStatus(BloodUnitAction::ProcessedToComponent, BloodUnitStatus::Quarantined))->toBeNull()
        ->and($this->lifecycle->nextStatus(BloodUnitAction::ProcessedToComponent, BloodUnitStatus::Stored))->toBeNull()
        ->and($this->lifecycle->nextStatus(BloodUnitAction::ProcessedFromWholeBlood, BloodUnitStatus::Stored))->toBeNull();
});

it('leaves a stored unit only through the four documented exits', function (): void {
    // Guards the shape the R4.2 phase 9 UI will read: from STORED the only
    // actions that change the status are ISSUED, TRANSFERRED (courier handoff),
    // EXPIRED (the timer) and DISCARDED (staff discard it). Everything else available at STORED is a
    // same-status event - reserving a destination, crossmatching - or is not
    // available at all, notably any screening action.
    $actions = $this->lifecycle->availableActions(BloodUnitStatus::Stored);

    $statusChanging = array_values(array_filter(
        $actions,
        fn (BloodUnitAction $action): bool => $this->lifecycle->nextStatus($action, BloodUnitStatus::Stored) !== BloodUnitStatus::Stored,
    ));

    expect($statusChanging)->toEqualCanonicalizing([
        BloodUnitAction::Issued,
        BloodUnitAction::Transferred,
        BloodUnitAction::Expired,
        BloodUnitAction::Discarded,
    ])->and($actions)->toContain(BloodUnitAction::Reserved)
        ->and($actions)->toContain(BloodUnitAction::ReservationCleared)
        ->and($actions)->toContain(BloodUnitAction::PassedCrossmatching)
        ->and($actions)->toContain(BloodUnitAction::FailedCrossmatching)
        ->and($actions)->toContain(BloodUnitAction::Aliquoted)
        ->and($actions)->not->toContain(BloodUnitAction::PassedScreening);
});

it('resolves a correction to the same status the table derives for that event', function (): void {
    $correction = new BloodUnitTimelineCorrection;

    // R4.2.8 recomputes blood_units.status "from the chronologically last
    // non-voided event", and blood_unit_timeline carries no status column - so
    // the recompute has to derive the status from the event alone. Every action
    // it can resolve must therefore land on exactly what the consolidated
    // table derives, or a correction would quietly disagree with every
    // ordinary transition.
    $resolvable = [
        [BloodUnitAction::PassedScreening, BloodUnitStatus::Stored],
        [BloodUnitAction::ReturnedUnopened, BloodUnitStatus::Stored],
        [BloodUnitAction::PassedCrossmatching, BloodUnitStatus::Stored],
        [BloodUnitAction::FailedCrossmatching, BloodUnitStatus::Stored],
        [BloodUnitAction::Reserved, BloodUnitStatus::Stored],
        [BloodUnitAction::ReservationCleared, BloodUnitStatus::Stored],
        [BloodUnitAction::Stored, BloodUnitStatus::Stored],
        [BloodUnitAction::Issued, BloodUnitStatus::Issued],
        [BloodUnitAction::FailedScreening, BloodUnitStatus::ToDiscard],
        [BloodUnitAction::Expired, BloodUnitStatus::ToDiscard],
        [BloodUnitAction::Discarded, BloodUnitStatus::Discarded],
    ];

    foreach ($resolvable as [$action, $expected]) {
        // Checked against every status the action is legal from, so the
        // recompute's answer is provably independent of the unit's current
        // standing - which is the property that makes it safe to run at all.
        //
        // Containment rather than equality, because one action legitimately
        // derives two statuses: a PASSED_SCREENING on a PROCESSED_TO_COMPONENT
        // root is the documented traceability-only row that records the shared
        // result without moving the status. The recompute returns the real
        // move, which is the only one a correction could ever want.
        $fromTable = collect(BloodUnitStatus::cases())
            ->map(fn (BloodUnitStatus $status): ?BloodUnitStatus => $this->lifecycle->nextStatus($action, $status))
            ->filter()
            ->unique();

        expect($correction->resolveStatus($action))->toBe($expected)
            ->and($fromTable->all())->toContain($expected);
    }
});

it('leaves the creation actions unresolvable, so a recompute cannot guess', function (): void {
    $correction = new BloodUnitTimelineCorrection;

    // These write a unit or create a derived one, and their target status is a
    // staff decision the timeline row does not carry - COLLECTED lands on
    // PROCESSING or QUARANTINED, ALIQUOTED_FROM_PARENT inherits its parent.
    // Resolving them would mean inventing a value, so the recompute refuses
    // instead, which is also why a correction refuses to backdate one.
    foreach ([
        BloodUnitAction::Added,
        BloodUnitAction::Collected,
        BloodUnitAction::ProcessedToComponent,
        BloodUnitAction::ProcessedFromWholeBlood,
        BloodUnitAction::Aliquoted,
        BloodUnitAction::AliquotedFromParent,
        BloodUnitAction::Transferred,
    ] as $action) {
        expect($correction->resolveStatus($action))->toBeNull();
    }
});
