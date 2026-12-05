<?php

use App\Actions\ProcessComponentAction;
use App\Actions\RecordScreeningResultAction;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\ProfileBlockStatus;
use App\Enums\RequestUnitStatus;
use App\Enums\ScreeningResult;
use App\Models\Audit;
use App\Models\BloodUnit;
use App\Models\DonationAttempt;
use Database\Seeders\AuditActionTypeSeeder;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R4.2.4 — the shared donation screening result and its cascade.
|
| Pilot-tube testing happens once per donation, not per derived unit, so the
| result is recorded once and applied to every unit sharing the root's root_id.
| Each unit still gets its own domain-log row.
*/

function screeningFixture(BloodUnitStatus $status = BloodUnitStatus::Quarantined): array
{
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);

    return [$bank, $staff, T::unit($bank, $staff, $status)];
}

beforeEach(function (): void {
    T::seedReferenceData();
});

it('passes every unit in the family and stamps non-reactivity on each', function (): void {
    [$bank, $staff, $root] = screeningFixture(BloodUnitStatus::Processing);

    $child = app(ProcessComponentAction::class)
        ->handle($root, ['components' => [[
            'component' => 'PACKED_RBC',
            'volume_ml' => 250,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'additive_solution' => 'SAGM',
        ]]], $staff)
        ->first();

    $applied = app(RecordScreeningResultAction::class)->handle(
        $child,
        ['result' => 'PASSED'],
        $staff,
    );

    expect($applied)->toHaveCount(2)
        // R4.2.4: a root that already went terminal at PROCESSED_TO_COMPONENT
        // takes the traceability row but never changes status again.
        ->and($root->refresh()->status)->toBe(BloodUnitStatus::ProcessedToComponent)
        ->and($child->refresh()->status)->toBe(BloodUnitStatus::Stored);

    // The five markers are written on a pass, on every member.
    foreach ([$root->refresh(), $child->refresh()] as $member) {
        expect($member->malaria)->toBeFalse()
            ->and($member->hbsag)->toBeFalse()
            ->and($member->final_screened_at)->not->toBeNull();
    }
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('records a per-unit row even though the underlying test was single', function (): void {
    [$bank, $staff, $root] = screeningFixture(BloodUnitStatus::Processing);

    $child = app(ProcessComponentAction::class)
        ->handle($root, ['components' => [[
            'component' => 'PACKED_RBC',
            'volume_ml' => 250,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'additive_solution' => 'SAGM',
        ]]], $staff)
        ->first();

    app(RecordScreeningResultAction::class)->handle($child, ['result' => 'PASSED'], $staff);

    expect($root->refresh()->timeline()->pluck('action')->all())
        ->toContain(BloodUnitAction::PassedScreening)
        ->and($child->refresh()->timeline()->pluck('action')->all())
        ->toContain(BloodUnitAction::PassedScreening);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('does not stamp non-reactivity on a donation that failed its test', function (): void {
    // Asserting non-reactivity across the board on a failed donation would be
    // a false clinical record in the dangerous direction.
    [$bank, $staff, $unit] = screeningFixture();

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED'], $staff);

    $unit->refresh();

    expect($unit->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($unit->malaria)->toBeNull()
        ->and($unit->hbsag)->toBeNull()
        ->and($unit->final_screened_at)->not->toBeNull();
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('permanently blocks further derivation from a failed donation', function (): void {
    [$bank, $staff, $unit] = screeningFixture();

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED'], $staff);

    expect(fn () => app(ProcessComponentAction::class)->handle(
        $unit->refresh(),
        ['components' => [[
            'component' => 'PACKED_RBC',
            'volume_ml' => 250,
            'min_temp_c' => 1,
            'max_temp_c' => 6,
            'additive_solution' => 'SAGM',
        ]]],
        $staff,
    ))->toThrow(ValidationException::class);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('advances a linked slot on a pass and reopens it on a fail', function (): void {
    [$bank, $staff, $unit] = screeningFixture();

    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit->update(['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);

    app(RecordScreeningResultAction::class)->handle($unit->fresh(), ['result' => 'PASSED'], $staff);

    // The unit is STORED at the requesting facility, so the slot goes ON_SITE.
    expect($slot->refresh()->status)->toBe(RequestUnitStatus::OnSite);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('reverts a linked slot to pending when the donation fails', function (): void {
    [$bank, $staff, $unit] = screeningFixture();

    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit->update(['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);

    app(RecordScreeningResultAction::class)->handle($unit->fresh(), ['result' => 'FAILED'], $staff);

    $unit->refresh();

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($unit->request_unit_id)->toBeNull()
        ->and($unit->request_id)->toBeNull();
});

beforeEach(function (): void {
    T::seedReferenceData();
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('defers the donor on the attempt that collected the donation', function (): void {
    [$bank, $staff, $unit] = screeningFixture();

    $donor = T::donor(T::profile('Deferred', 'Donor'));
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $bank->getKey(),
        'status' => 'DONATED',
        'started_at' => now()->subDay(),
        'ended_at' => now()->subDay(),
        'created_by' => $staff->getKey(),
        'created_at' => now()->subDay(),
        'updated_by' => $staff->getKey(),
        'updated_at' => now()->subDay(),
    ]);
    $attempt->update(['collected_blood_id' => $unit->root_id]);

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED'], $staff);

    $donor->refresh();

    expect($donor->deferral_status)->toBe(DeferralSeverity::Permanent)
        ->and($donor->deferral_source_attempt_id)->toBe($attempt->getKey())
        ->and($donor->deferred_until)->toBeNull()
        ->and($attempt->refresh()->timeline()->pluck('action')->all())
        ->toContain(DonationAction::Deferred);
});

beforeEach(function (): void {
    T::seedReferenceData();
});

it('still records the result on a blocked donor\'s collected unit and applies the deferral to the donor (R2.2, R4.2.4, B25)', function (): void {
    [$bank, $staff, $unit] = screeningFixture();

    $donor = T::donor(T::profile('Blocked', 'Donor'));
    $donor->profile->update(['block_status' => ProfileBlockStatus::Blocked]);
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $bank->getKey(),
        'status' => 'DONATED',
        'started_at' => now()->subDay(),
        'ended_at' => now()->subDay(),
        'created_by' => $staff->getKey(),
        'created_at' => now()->subDay(),
        'updated_by' => $staff->getKey(),
        'updated_at' => now()->subDay(),
    ]);
    $attempt->update(['collected_blood_id' => $unit->root_id]);

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED'], $staff);

    // The safety record is not withdrawn by a block: the result stands and the deferral is applied automatically.
    expect($unit->refresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($donor->refresh()->deferral_status)->toBe(DeferralSeverity::Permanent)
        ->and($donor->deferral_source_attempt_id)->toBe($attempt->getKey());
});

it('records the result on the rest of the family when one member already expired (R4.2.4)', function (string $result): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $root = T::unit($bank, $staff, BloodUnitStatus::ProcessedToComponent);
    $rbc = T::unit($bank, $staff, BloodUnitStatus::Quarantined, ['root_id' => $root->serial_number, 'parent_id' => $root->serial_number, 'component' => 'PACKED_RBC']);
    $platelets = T::unit($bank, $staff, BloodUnitStatus::ToDiscard, ['root_id' => $root->serial_number, 'parent_id' => $root->serial_number, 'component' => 'PLATELETS']);
    $gone = T::unit($bank, $staff, BloodUnitStatus::Discarded, ['root_id' => $root->serial_number, 'parent_id' => $root->serial_number, 'component' => 'FRESH_FROZEN_PLASMA']);

    app(RecordScreeningResultAction::class)->handle($rbc, ['result' => $result], $staff);

    $action = $result === 'PASSED' ? BloodUnitAction::PassedScreening : BloodUnitAction::FailedScreening;

    expect($rbc->refresh()->status)->toBe($result === 'PASSED' ? BloodUnitStatus::Stored : BloodUnitStatus::ToDiscard)
        // The expired member keeps its status but gets the result entry.
        ->and($platelets->refresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($platelets->timeline()->where('action', $action)->count())->toBe(1)
        // A confirmed disposal is closed.
        ->and($gone->refresh()->timeline()->count())->toBe(0);
})->with(['PASSED', 'FAILED']);

it('refuses a second result when no unit of the donation is still waiting for it (R4.2.4)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $root = T::unit($bank, $staff, BloodUnitStatus::ProcessedToComponent);
    $expired = T::unit($bank, $staff, BloodUnitStatus::ToDiscard, ['root_id' => $root->serial_number, 'parent_id' => $root->serial_number, 'component' => 'PLATELETS']);

    expect(fn () => app(RecordScreeningResultAction::class)->handle($expired, ['result' => 'FAILED'], $staff))
        ->toThrow(ValidationException::class);

    expect($expired->refresh()->timeline()->count())->toBe(0);
});

it('defers the donor permanently for a reactive result on any of the five tests, whatever severity is sent, and writes the reason itself (R4.2.4)', function (string $test): void {
    [$bank, $staff, $unit] = screeningFixture();

    $donor = T::donor(T::profile('Reactive', 'Donor'));
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $bank->getKey(),
        'status' => 'DONATED',
        'started_at' => now()->subDay(),
        'ended_at' => now()->subDay(),
        'created_by' => $staff->getKey(),
        'created_at' => now()->subDay(),
        'updated_by' => $staff->getKey(),
        'updated_at' => now()->subDay(),
    ]);
    $attempt->update(['collected_blood_id' => $unit->root_id]);

    // A shorter deferral sent in with the result is not a choice the action offers.
    app(RecordScreeningResultAction::class)->handle($unit, [
        'result' => 'FAILED',
        'reactive' => [$test],
        'deferral' => DeferralSeverity::Temporary->value,
        'amount' => 2,
        'unit' => 'weeks',
    ], $staff);

    $entry = $attempt->refresh()->timeline()->where('action', DonationAction::Deferred)->first();

    expect($donor->refresh()->deferral_status)->toBe(DeferralSeverity::Permanent)
        ->and($donor->deferred_until)->toBeNull()
        // B76: the reason never names a test, and nothing else on the entry does either.
        ->and($entry->details['severity'])->toBe(DeferralSeverity::Permanent->value)
        ->and($entry->details['reason'])->toBe('Failed screening.')
        ->and($entry->details)->not->toHaveKey('reactive');
})->with(['malaria', 'syphilis_tpha', 'hbsag', 'hiv_ag_ab', 'anti_hcv']);

it('records which tests reacted and which did not, never names one in the log, and refuses a result that contradicts the ticked tests (R4.2.4, B76)', function (): void {
    [$bank, $staff, $unit] = screeningFixture();

    // A failed result must name the test or tests that reacted, and a passed one has none.
    expect(fn () => app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED', 'reactive' => []], $staff))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'PASSED', 'reactive' => ['hbsag']], $staff))
        ->toThrow(ValidationException::class);

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED', 'reactive' => ['malaria']], $staff);

    $fresh = $unit->fresh();

    expect($fresh->only(['malaria', 'syphilis_tpha', 'hbsag', 'hiv_ag_ab', 'anti_hcv']))
        ->toBe(['malaria' => true, 'syphilis_tpha' => false, 'hbsag' => false, 'hiv_ag_ab' => false, 'anti_hcv' => false])
        ->and($fresh->timeline()->where('action', BloodUnitAction::FailedScreening)->first()->description)->toBe('Donation screening failed.')
        ->and($fresh->screeningResult())->toBe(ScreeningResult::Failed);
});

it('refuses the result once the donation\'s whole-blood unit has expired, and holds the waiting units for discard (R4.2.4, B79)', function (): void {
    $bank = T::facility('Ormoc Blood Bank');
    $staff = T::staff(T::user(T::profile()), $bank);
    $root = T::unit($bank, $staff, BloodUnitStatus::ProcessedToComponent, ['expiration' => now()->subDay()]);
    // A component that lasts longer than the whole-blood unit it came from.
    $waiting = T::unit($bank, $staff, BloodUnitStatus::Quarantined, [
        'root_id' => $root->serial_number,
        'parent_id' => $root->serial_number,
        'expiration' => now()->addDays(300),
    ], 'FRESH_FROZEN_PLASMA');

    expect(fn () => app(RecordScreeningResultAction::class)->handle($waiting, ['result' => 'PASSED'], $staff))
        ->toThrow(ValidationException::class, 'No unit of this donation is awaiting its screening result');

    // The refusal does not undo it: the unit stays held for discard.
    expect($waiting->fresh()->status)->toBe(BloodUnitStatus::ToDiscard);
});

/** A donation's collecting attempt, for the donor and the facility asked for blood, tied to the unit's root. */
function attemptFor(BloodUnit $unit, $bank, $staff, array $attributes = []): DonationAttempt
{
    $donor = T::donor(T::profile('Donor', 'Typed'));
    $attempt = DonationAttempt::factory()->create([
        'donor_id' => $donor->id,
        'blood_bank_id' => $bank->getKey(),
        'status' => 'DONATED',
        'started_at' => now()->subDay(),
        'ended_at' => now()->subDay(),
        'created_by' => $staff->getKey(),
        'created_at' => now()->subDay(),
        'updated_by' => $staff->getKey(),
        'updated_at' => now()->subDay(),
        ...$attributes,
    ]);
    $attempt->update(['collected_blood_id' => $unit->root_id]);

    return $attempt;
}

it('changes nothing when the blood type confirmed is the one the units carry (R4.2.4, B167)', function (): void {
    [$bank, $staff, $unit] = screeningFixture();
    $attempt = attemptFor($unit, $bank, $staff);

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'PASSED', 'blood_group' => 'O+'], $staff);

    expect($unit->fresh()->type)->toBe('O')
        ->and($unit->fresh()->timeline()->where('action', BloodUnitAction::PassedScreening)->first()->description)->toBe('Donation screening passed.')
        ->and($attempt->donor->fresh()->version)->toBe($attempt->donor->version);
});

it('gives every unit of the donation the blood type the screening found, logs it on each and moves the donor\'s record (R4.2.4, B167)', function (): void {
    (new AuditActionTypeSeeder)->run();
    [$bank, $staff, $root] = screeningFixture(BloodUnitStatus::Processing);
    $attempt = attemptFor($root, $bank, $staff);

    $child = app(ProcessComponentAction::class)
        ->handle($root, ['components' => [[
            'component' => 'PACKED_RBC', 'volume_ml' => 250, 'min_temp_c' => 1, 'max_temp_c' => 6, 'additive_solution' => 'SAGM',
        ]]], $staff)
        ->first();

    app(RecordScreeningResultAction::class)->handle($child, ['result' => 'PASSED', 'blood_group' => 'A-'], $staff);

    foreach ([$root->fresh(), $child->fresh()] as $member) {
        expect($member->type)->toBe('A')->and($member->rh_factor)->toBe('NEGATIVE')
            ->and($member->timeline()->where('action', BloodUnitAction::PassedScreening)->first()->description)->toContain('Blood type changed from O+ to A-');
    }

    $donor = $attempt->donor->fresh();

    expect($child->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($donor->blood_type)->toBe('A')->and($donor->rh_factor)->toBe('NEGATIVE')
        ->and(Audit::query()->where('subject_type', 'donors')->where('subject_id', $donor->getKey())->sole()->details)->toMatchArray(['from' => 'O+', 'to' => 'A-']);
});

it('unlinks a unit from a request of another blood type when the screening finds another, and stores it as stock of the type found (R4.2.4, B167)', function (): void {
    (new AuditActionTypeSeeder)->run();
    [$bank, $staff, $unit] = screeningFixture();
    attemptFor($unit, $bank, $staff);

    $request = T::request($bank, $staff, 'O', 'POSITIVE');
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit->update(['request_id' => $request->getKey(), 'request_unit_id' => $slot->getKey()]);

    app(RecordScreeningResultAction::class)->handle($unit->fresh(), ['result' => 'PASSED', 'blood_group' => 'B+'], $staff);

    $unit->refresh();

    expect($slot->refresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($unit->request_unit_id)->toBeNull()->and($unit->request_id)->toBeNull()
        ->and($unit->type)->toBe('B')
        ->and($unit->status)->toBe(BloodUnitStatus::Stored);
});

it('applies the blood type found to a failed result too, so the donor\'s record is corrected as the donor is deferred (R4.2.4, B167)', function (): void {
    (new AuditActionTypeSeeder)->run();
    [$bank, $staff, $unit] = screeningFixture();
    $attempt = attemptFor($unit, $bank, $staff);

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED', 'reactive' => ['hbsag'], 'blood_group' => 'AB+'], $staff);

    $donor = $attempt->donor->fresh();

    expect($unit->fresh()->type)->toBe('AB')
        ->and($donor->blood_type)->toBe('AB')->and($donor->rh_factor)->toBe('POSITIVE')
        ->and($donor->deferral_status)->toBe(DeferralSeverity::Permanent);
});

it('takes the units out of the batch of a facility that asked for another type, and keeps them there when it left the type to the donor (R4.2.4, R4.2.10, B167)', function (): void {
    (new AuditActionTypeSeeder)->run();
    [$bank, $staff, $asked] = screeningFixture();
    $other = T::facility('Receiving Bank');
    $asked->update(['expiration' => now()->addDays(35)]);
    T::putInBatch($asked, $other->bsf_id, $staff);
    attemptFor($asked, $bank, $staff, ['walkin_intended_bsf_id' => $other->bsf_id, 'walkin_collection_path' => 'QUARANTINED', 'walkin_blood_type' => 'O', 'walkin_rh_factor' => 'POSITIVE']);

    // The facility asked for O+, and the screening finds A-: it is no use to them.
    app(RecordScreeningResultAction::class)->handle($asked->fresh(), ['result' => 'PASSED', 'blood_group' => 'A-'], $staff);

    expect($asked->fresh()->batch_id)->toBeNull()->and($asked->fresh()->type)->toBe('A');

    // The facility left the type to the donor's own: the units keep their reservation and take the type found.
    $left = T::unit($bank, $staff, BloodUnitStatus::Quarantined);
    T::putInBatch($left, $other->bsf_id, $staff);
    attemptFor($left, $bank, $staff, ['walkin_intended_bsf_id' => $other->bsf_id, 'walkin_collection_path' => 'QUARANTINED']);

    app(RecordScreeningResultAction::class)->handle($left->fresh(), ['result' => 'PASSED', 'blood_group' => 'B-'], $staff);

    expect($left->fresh()->batch_id)->not->toBeNull()->and($left->fresh()->type)->toBe('B');
});

it('refuses a blood type that is not one of the eight (R4.2.4, B167)', function (): void {
    [$bank, $staff, $unit] = screeningFixture();

    expect(fn () => app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'PASSED', 'blood_group' => 'C+'], $staff))
        ->toThrow(ValidationException::class);
});

/** A donation whose units are gone: the whole-blood root (processed), a component held for discard, and one whose disposal is confirmed. */
function goneDonation($bank, $staff): array
{
    $root = T::unit($bank, $staff, BloodUnitStatus::ProcessedToComponent);
    $held = T::unit($bank, $staff, BloodUnitStatus::ToDiscard, ['root_id' => $root->serial_number, 'parent_id' => $root->serial_number, 'component' => 'PLATELETS']);
    $gone = T::unit($bank, $staff, BloodUnitStatus::Discarded, ['root_id' => $root->serial_number, 'parent_id' => $root->serial_number, 'component' => 'FRESH_FROZEN_PLASMA']);

    return [$root, $held, $gone];
}

it('records a reactive result on a donation whose units are gone: the markers are written on every unit, a confirmed-closed one included, nothing moves, and the donor is deferred (R4.2.4, B167)', function (): void {
    (new AuditActionTypeSeeder)->run();
    [$bank, $staff] = [T::facility('Ormoc Blood Bank'), null];
    $staff = T::staff(T::user(T::profile()), $bank);
    [$root, $held, $gone] = goneDonation($bank, $staff);
    $attempt = attemptFor($root, $bank, $staff);

    app(RecordScreeningResultAction::class)->handle($root, ['result' => 'FAILED', 'reactive' => ['hbsag'], 'blood_group' => 'NONE'], $staff);

    foreach ([$root, $held, $gone] as $member) {
        $fresh = $member->fresh();

        expect($fresh->hbsag)->toBeTrue()->and($fresh->malaria)->toBeFalse()->and($fresh->final_screened_at)->not->toBeNull();
    }

    expect($root->fresh()->status)->toBe(BloodUnitStatus::ProcessedToComponent)
        ->and($held->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($gone->fresh()->status)->toBe(BloodUnitStatus::Discarded)
        // A unit that takes an entry gets one; the confirmed-closed one is written as it is.
        ->and($held->fresh()->timeline()->where('action', BloodUnitAction::FailedScreening)->count())->toBe(1)
        ->and($gone->fresh()->timeline()->count())->toBe(0)
        ->and($attempt->donor->fresh()->deferral_status)->toBe(DeferralSeverity::Permanent)
        ->and($attempt->refresh()->timeline()->pluck('action')->all())->toContain(DonationAction::Deferred);
});

it('records a passing result on a donation that yielded no components without storing or reviving anything, and only once (R4.2.4, B167)', function (): void {
    [$bank, $staff, $root] = screeningFixture(BloodUnitStatus::ProcessedToComponent);
    $attempt = attemptFor($root, $bank, $staff);
    [$expired] = [T::unit($bank, $staff, BloodUnitStatus::ToDiscard, ['root_id' => $root->serial_number, 'parent_id' => $root->serial_number, 'component' => 'PACKED_RBC'])];

    app(RecordScreeningResultAction::class)->handle($root, ['result' => 'PASSED'], $staff);

    expect($root->fresh()->malaria)->toBeFalse()->and($root->fresh()->final_screened_by)->not->toBeNull()
        ->and($root->fresh()->status)->toBe(BloodUnitStatus::ProcessedToComponent)
        // A pass is not a way back into stock.
        ->and($expired->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($attempt->donor->fresh()->deferral_status)->toBeNull()
        ->and(fn () => app(RecordScreeningResultAction::class)->handle($root->fresh(), ['result' => 'FAILED', 'reactive' => ['hbsag']], $staff))
        ->toThrow(ValidationException::class, 'No unit of this donation is awaiting');
});

it('moves the donor\'s recorded type with a late result, and leaves the units as they are (R4.2.4, B167)', function (): void {
    (new AuditActionTypeSeeder)->run();
    [$bank, $staff, $root] = screeningFixture(BloodUnitStatus::ProcessedToComponent);
    $attempt = attemptFor($root, $bank, $staff);

    app(RecordScreeningResultAction::class)->handle($root, ['result' => 'PASSED', 'blood_group' => 'B-'], $staff);

    expect($attempt->donor->fresh()->blood_type)->toBe('B')->and($attempt->donor->fresh()->rh_factor)->toBe('NEGATIVE')
        ->and($root->fresh()->type)->toBe('O');
});

it('refuses a result for a donation still being processed, one not made here, or a time before the collection or in the future (R4.2.4, B167)', function (): void {
    [$bank, $staff, $processing] = screeningFixture(BloodUnitStatus::Processing);
    attemptFor($processing, $bank, $staff);

    expect(fn () => app(RecordScreeningResultAction::class)->handle($processing, ['result' => 'PASSED'], $staff))
        ->toThrow(ValidationException::class, 'No unit of this donation is awaiting');

    $notHere = T::unit($bank, $staff, BloodUnitStatus::ProcessedToComponent);

    expect(fn () => app(RecordScreeningResultAction::class)->handle($notHere, ['result' => 'PASSED'], $staff))
        ->toThrow(ValidationException::class, 'No unit of this donation is awaiting');

    $root = T::unit($bank, $staff, BloodUnitStatus::ProcessedToComponent);
    attemptFor($root, $bank, $staff);

    expect(fn () => app(RecordScreeningResultAction::class)->handle($root, ['result' => 'PASSED', 'occurred_at' => now()->subDays(3)->toDateTimeString()], $staff))
        ->toThrow(ValidationException::class, 'before the donation was collected')
        ->and(fn () => app(RecordScreeningResultAction::class)->handle($root, ['result' => 'PASSED', 'occurred_at' => now()->addHour()->toDateTimeString()], $staff))
        ->toThrow(ValidationException::class, 'future');
});
