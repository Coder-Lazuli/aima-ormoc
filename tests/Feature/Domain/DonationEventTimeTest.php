<?php

use App\Actions\RecordDonationStageAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BloodUnitAction;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodDrive;
use App\Models\BloodUnit;
use App\Models\DonationAttempt;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R4.1 (drafted) - when a step of an attempt happened.
|
| A step happens when it is recorded, or at the time staff state: never in the future and never
| before the previous event on the attempt. Being outside the linked drive's hours, or recorded
| after the fact, is kept on the entry and never refused. A deferral is recorded when it is made.
| The collection's one moment is the unit's collection time, the attempt's end and the DONATED
| entry, so eligibility (R6.3) reads the same date whichever it asks.
*/

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::create(2026, 10, 15, 14, 0, 0));

    $this->bank = T::facility('Event Bank');
    $this->staff = T::staff(T::user(T::profile('Event', 'Staff')), $this->bank);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** An attempt that began three hours ago, stated, at this bank. */
function eventAttempt(array $options = []): DonationAttempt
{
    $donor = T::donor(T::profile('Donor'.uniqid()));

    return app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: test()->bank,
        actor: test()->staff,
        fromBloodDriveId: $options['drive'] ?? null,
        startedAt: now()->subHours(3),
    );
}

function eventStage(DonationAttempt $attempt, DonationAction $action, array $data, ?Carbon $at = null): DonationAttempt
{
    return app(RecordDonationStageAction::class)->handle(
        $attempt, $action, $data, test()->staff, baseVersion: $attempt->version, occurredAt: $at,
    );
}

it('records a step at the time staff state, on the attempt and on the entry (R4.1)', function (): void {
    $attempt = eventAttempt();
    $stated = now()->subHours(2)->setMinute(30);

    $after = eventStage($attempt, DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')], $stated);

    $entry = $after->timeline()->where('action', DonationAction::PassedInterview)->firstOrFail();

    expect($after->status)->toBe(DonationAttemptStatus::WaitingExamination)
        ->and($entry->occured_at->equalTo($stated))->toBeTrue()
        ->and($entry->details)->toHaveKey('recorded_after_the_fact', true);
});

it('records a step now when no time is stated, with nothing extra on the entry (R4.1)', function (): void {
    $after = eventStage(eventAttempt(), DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')]);

    $entry = $after->timeline()->where('action', DonationAction::PassedInterview)->firstOrFail();

    expect($entry->occured_at->equalTo(now()))->toBeTrue()
        ->and($entry->details)->toBeNull();
});

it('refuses a time in the future (R4.1)', function (): void {
    expect(fn () => eventStage(eventAttempt(), DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')], now()->addMinute()))
        ->toThrow(ValidationException::class, 'future');
});

it('refuses a time before the attempt began, and before the previous step (R4.1)', function (): void {
    $attempt = eventAttempt();

    expect(fn () => eventStage($attempt, DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')], now()->subHours(4)))
        ->toThrow(ValidationException::class, 'before the attempt began');

    $attempt = eventStage($attempt, DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')], now()->subHours(2));

    expect(fn () => eventStage($attempt, DonationAction::PassedPhysicalExamination, [
        'examined_by' => ppl('Dr E'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => 36.5,
        'pulse_rate_bpm' => 70, 'weight_kg' => 60,
    ], now()->subHours(2)->subMinutes(30)))
        ->toThrow(ValidationException::class, 'previous step');

    // refused, so nothing was written
    expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::WaitingExamination);
});

it('accepts a time in the same minute as the previous step (R4.1)', function (): void {
    $attempt = eventAttempt();
    $attempt = eventStage($attempt, DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')], now()->subHour()->setSecond(40));

    $after = eventStage($attempt, DonationAction::PassedPhysicalExamination, [
        'examined_by' => ppl('Dr E'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => 36.5,
        'pulse_rate_bpm' => 70, 'weight_kg' => 60,
    ], now()->subHour()->setSecond(0));

    expect($after->status)->toBe(DonationAttemptStatus::WaitingCheckup);
});

it('ends a cancelled attempt at the stated time (R4.1)', function (): void {
    $stated = now()->subHour();

    $after = eventStage(eventAttempt(), DonationAction::DonorCancelled, ['outcome_notes' => 'Left before the interview'], $stated);

    expect($after->status)->toBe(DonationAttemptStatus::DonorCancelled)
        ->and($after->ended_at->equalTo($stated))->toBeTrue()
        ->and($after->timeline()->where('action', DonationAction::DonorCancelled)->firstOrFail()->occured_at->equalTo($stated))->toBeTrue();
});

it('records a deferral when it is made, or at the time staff state, counting its length from that time (R4.1, R4.2.4)', function (): void {
    $attempt = eventAttempt();

    $now = eventStage($attempt, DonationAction::Deferred, ['severity' => DeferralSeverity::Temporary->value, 'outcome_notes' => 'Low hemoglobin', 'amount' => 2, 'unit' => 'weeks', 'interviewed_by' => ppl('Dr Now')]);

    expect($now->ended_at->equalTo(now()))->toBeTrue();

    $attempt = eventAttempt();
    $stated = now()->subHours(2);

    $after = eventStage($attempt, DonationAction::Deferred, [
        'severity' => DeferralSeverity::Temporary->value, 'outcome_notes' => 'Low hemoglobin', 'amount' => 2, 'unit' => 'weeks', 'interviewed_by' => ppl('Dr Late'),
    ], $stated);

    $entry = $after->timeline()->where('action', DonationAction::Deferred)->sole();

    expect($after->ended_at->format('Y-m-d H:i'))->toBe($stated->format('Y-m-d H:i'))
        ->and($entry->occured_at->format('Y-m-d H:i'))->toBe($stated->format('Y-m-d H:i'))
        ->and($entry->details['recorded_after_the_fact'])->toBeTrue()
        ->and($entry->details['stage'])->toBe('interview')
        ->and($after->interviewed_by)->toBe('DR LATE')
        ->and($after->donor->fresh()->deferred_until->toDateString())->toBe($stated->copy()->addWeeks(2)->toDateString());
});

it('refuses a stated deferral time in the future or before the previous event (R4.1)', function (): void {
    $attempt = eventAttempt();

    expect(fn () => eventStage($attempt, DonationAction::Deferred, ['severity' => DeferralSeverity::Temporary->value, 'outcome_notes' => 'x', 'interviewed_by' => ppl('Dr I')], now()->addHour()))
        ->toThrow(ValidationException::class, 'in the future')
        ->and(fn () => eventStage($attempt, DonationAction::Deferred, ['severity' => DeferralSeverity::Temporary->value, 'outcome_notes' => 'x', 'interviewed_by' => ppl('Dr I')], now()->subHours(4)))
        ->toThrow(ValidationException::class, 'before');
});

it('collects at the stated time: the unit, the attempt\'s end and the DONATED entry are one moment (R4.1, R6.3)', function (): void {
    $attempt = eventAttempt();
    $stated = now()->subMinutes(20);

    foreach ([
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')]],
        [DonationAction::PassedPhysicalExamination, ['examined_by' => ppl('Dr E'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => 36.5, 'pulse_rate_bpm' => 70, 'weight_kg' => 60]],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr C')]],
        [DonationAction::PassedInitialScreening, ['screened_by' => ppl('N'), 'blood_type' => 'O', 'rh_factor' => 'POSITIVE', 'hemoglobin' => '14']],
    ] as $index => [$action, $data]) {
        $attempt = eventStage($attempt, $action, $data, now()->subHours(2)->addMinutes($index * 10));
    }

    $after = eventStage($attempt, DonationAction::Donated, [
        'collected_by' => ppl('Phlebotomist'), 'blood_type' => 'O', 'rh_factor' => 'POSITIVE', 'anticoagulant' => 'CPDA_1',
        'collection_path' => 'PROCESSING', 'volume_ml' => 450,
        'min_temp_c' => 1, 'max_temp_c' => 6, 'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
    ], $stated);

    $unit = BloodUnit::query()->findOrFail($after->collected_blood_id);
    $donated = $after->timeline()->where('action', DonationAction::Donated)->firstOrFail();

    expect($after->ended_at->equalTo($stated))->toBeTrue()
        ->and($donated->occured_at->equalTo($stated))->toBeTrue()
        ->and($unit->collection->equalTo($stated))->toBeTrue()
        ->and($unit->timeline()->where('action', BloodUnitAction::Collected)->firstOrFail()->occured_at->equalTo($stated))->toBeTrue()
        ->and($after->donor->standing()->lastDonatedOn->toDateString())->toBe($stated->toDateString());
});

it('keeps a step outside the linked drive\'s hours, and does not refuse it (R5.3)', function (): void {
    $drive = BloodDrive::factory()->hostedBy($this->bank)->create([
        'start' => now()->subHours(5),
        'end' => now()->subHours(2),
    ]);

    $attempt = eventAttempt(['drive' => $drive->getKey()]);

    $inside = eventStage($attempt, DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr I')], now()->subHours(2)->subMinutes(30));
    $outside = eventStage($inside, DonationAction::PassedPhysicalExamination, [
        'examined_by' => ppl('Dr E'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => 36.5,
        'pulse_rate_bpm' => 70, 'weight_kg' => 60,
    ], now()->subHour());

    $entries = fn (DonationAction $action) => $outside->timeline()->where('action', $action)->firstOrFail()->details;

    expect($entries(DonationAction::PassedInterview))->not->toHaveKey('outside_drive_window')
        ->and($entries(DonationAction::PassedPhysicalExamination))->toHaveKey('outside_drive_window', true);
});

it('refuses a deferral that does not name who did the step, as a pass does (R4.1)', function (): void {
    $attempt = eventAttempt();

    expect(fn () => eventStage($attempt, DonationAction::Deferred, ['severity' => DeferralSeverity::Temporary->value, 'outcome_notes' => 'x']))
        ->toThrow(ValidationException::class, 'Who did this step is required.');

    expect($attempt->fresh()->status->isOpen())->toBeTrue();
});
