<?php

use App\Actions\RecordDonationStageAction;
use App\Actions\RecordLateScreeningResultAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\Audit;
use App\Models\DonationAttempt;
use App\Models\Donor;
use Database\Seeders\AuditActionTypeSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R4.1 (B29, drafted) — the initial screening's result is recorded after an attempt ended without one, once and never
| edited. Nothing is passed or deferred; the donor's recorded type follows it only when no more recent result is on record.
*/

beforeEach(function (): void {
    Filament::setTenant(null);
    (new AuditActionTypeSeeder)->run();

    $this->donor = T::donor(T::profile());
    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Ana')), $this->bank);
});

/** The first stages of an attempt, passed in order: 'interview', 'examination', 'checkup', then 'screening'. */
function passStages(DonationAttempt $attempt, int $count, string $group = 'O+'): DonationAttempt
{
    foreach (array_slice([
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Dr Interviewer')]],
        [DonationAction::PassedPhysicalExamination, ['examined_by' => ppl('Dr Examiner'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => '36.5', 'pulse_rate_bpm' => 72, 'weight_kg' => '60.50']],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Dr Checkup')]],
        [DonationAction::PassedInitialScreening, ['screened_by' => ppl('Nurse Screen'), 'blood_group' => $group, 'hemoglobin' => '14.5']],
    ], 0, $count) as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle($attempt, $action, $data, test()->staff, baseVersion: $attempt->version);
    }

    return $attempt;
}

/** An attempt that was waiting for the initial screening when the donor cancelled: it ended without a screening result. */
function endedBeforeScreening(?Donor $donor = null): DonationAttempt
{
    $attempt = passStages(app(StartDonationAttemptAction::class)->handle($donor ?? test()->donor, test()->bank, test()->staff), 3);

    return app(RecordDonationStageAction::class)->handle($attempt, DonationAction::DonorCancelled, ['outcome_notes' => 'The donor left.'], test()->staff, baseVersion: $attempt->version);
}

/** @param  array<string, mixed>  $data */
function lateResult(DonationAttempt $attempt, array $data = []): DonationAttempt
{
    return app(RecordLateScreeningResultAction::class)->handle($attempt, [
        'screened_by' => ppl('Nurse Screen'),
        'blood_group' => 'A-',
        'hemoglobin' => '14.2',
        'occurred_at' => ($attempt->ended_at ?? now())->format('Y-m-d H:i:s'),
        ...$data,
    ], test()->staff, baseVersion: $attempt->version);
}

it('records the result on an attempt that ended before the screening, leaves its end alone and updates the donor\'s record (R4.1, B29)', function (): void {
    $this->donor->update(['blood_type' => null, 'rh_factor' => null]);
    $attempt = endedBeforeScreening();

    $recorded = lateResult($attempt);
    $entry = $recorded->timeline()->where('action', DonationAction::ScreeningResultRecorded)->sole();

    expect($recorded->status)->toBe(DonationAttemptStatus::DonorCancelled)
        ->and($recorded->ended_at->toIso8601String())->toBe($attempt->ended_at->toIso8601String())
        ->and($recorded->outcome_notes)->toBe('The donor left.')
        ->and($recorded->blood_type)->toBe('A')->and($recorded->rh_factor)->toBe('NEGATIVE')
        ->and((float) $recorded->hemoglobin)->toBe(14.2)
        ->and($recorded->screened_by)->not->toBeNull()
        ->and($entry->details)->toMatchArray(['stage' => 'screening', 'blood_type' => 'A-', 'donor_record' => 'Updated.'])
        // Nobody is deferred for it.
        ->and($this->donor->fresh()->deferral_status)->toBeNull()
        ->and($this->donor->fresh()->blood_type)->toBe('A')->and($this->donor->fresh()->rh_factor)->toBe('NEGATIVE');
});

it('records hemoglobin alone without touching the donor\'s type (R4.1, B29)', function (): void {
    $attempt = endedBeforeScreening();

    $recorded = lateResult($attempt, ['blood_group' => RecordLateScreeningResultAction::NONE, 'hemoglobin' => '11.0']);

    expect($recorded->blood_type)->toBeNull()
        ->and((float) $recorded->hemoglobin)->toBe(11.0)
        ->and($this->donor->fresh()->blood_type)->toBe('O')
        ->and($recorded->timeline()->where('action', DonationAction::ScreeningResultRecorded)->sole()->details)->not->toHaveKey('donor_record');
});

it('records it once, only for an ended attempt without a result, and never edits it (R4.1, B29)', function (): void {
    $open = app(StartDonationAttemptAction::class)->handle($this->donor, $this->bank, $this->staff);

    expect(fn () => lateResult($open))->toThrow(ValidationException::class, 'still open');

    $open = passStages($open, 3);
    $open = app(RecordDonationStageAction::class)->handle($open, DonationAction::DonorCancelled, ['outcome_notes' => 'The donor left.'], $this->staff, baseVersion: $open->version);
    $recorded = lateResult($open);

    expect(RecordLateScreeningResultAction::blockedReason($recorded))->toContain('already recorded')
        ->and(fn () => lateResult($recorded->fresh(), ['blood_group' => 'B+']))->toThrow(ValidationException::class, 'cannot be changed')
        ->and($recorded->fresh()->blood_type)->toBe('A');
});

it('refuses staff of another bank, a result with nothing in it, and an attempt that already has a screening result (R4.1, B29)', function (): void {
    $other = T::staff(T::user(T::profile('Other', 'Staff')), T::facility('Other Bank'));
    $ended = endedBeforeScreening();

    expect(fn () => app(RecordLateScreeningResultAction::class)->handle($ended, ['screened_by' => ppl('N'), 'blood_group' => 'A-', 'occurred_at' => $ended->ended_at->format('Y-m-d H:i:s')], $other))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => lateResult($ended, ['blood_group' => RecordLateScreeningResultAction::NONE, 'hemoglobin' => '']))
        ->toThrow(ValidationException::class, 'no result to record');

    // An attempt that ended before the donor was waiting for the screening (here, at the examination) is not offered it.
    $early = passStages(app(StartDonationAttemptAction::class)->handle(T::donor(T::profile('Early')), $this->bank, $this->staff), 1);
    $early = app(RecordDonationStageAction::class)->handle($early, DonationAction::DonorCancelled, ['outcome_notes' => 'Left early.'], $this->staff, baseVersion: $early->version);

    expect(RecordLateScreeningResultAction::isOffered($early))->toBeFalse()
        ->and(fn () => lateResult($early))->toThrow(ValidationException::class, 'before the donor was waiting');

    // An attempt that passed the screening and was cancelled after has its result already.
    $attempt = passStages(app(StartDonationAttemptAction::class)->handle(T::donor(T::profile('Second')), $this->bank, $this->staff), 4);
    $attempt = app(RecordDonationStageAction::class)->handle($attempt, DonationAction::DonorCancelled, ['outcome_notes' => 'Changed their mind.'], $this->staff, baseVersion: $attempt->version);

    expect(fn () => lateResult($attempt))->toThrow(ValidationException::class, 'already has an initial screening result');
});

it('holds the time of the result to while the attempt was open (R4.1, B29)', function (): void {
    $ended = endedBeforeScreening();

    expect(fn () => lateResult($ended, ['occurred_at' => $ended->started_at->copy()->subHour()->format('Y-m-d H:i:s')]))->toThrow(ValidationException::class, 'before the attempt started')
        ->and(fn () => lateResult($ended, ['occurred_at' => $ended->ended_at->copy()->addHour()->format('Y-m-d H:i:s')]))->toThrow(ValidationException::class);
});

it('leaves the donor\'s record alone when a more recent result is on record, and replaces it when this one is the most recent (R4.1, B29)', function (): void {
    $this->travelTo(now()->startOfMinute());
    $ended = endedBeforeScreening();
    $foundAt = $ended->ended_at->copy();

    // The donor then donates again and is screened as B+: a more recent result.
    $this->travel(2)->hours();
    passStages(app(StartDonationAttemptAction::class)->handle($this->donor->fresh(), $this->bank, $this->staff), 4, 'B+');

    expect($this->donor->fresh()->blood_type)->toBe('B');

    // The old attempt's result arrives afterwards: it is recorded on that attempt, and the donor's record is not touched.
    $this->travel(1)->hours();
    $recorded = lateResult($ended, ['blood_group' => 'A-', 'occurred_at' => $foundAt->format('Y-m-d H:i:s')]);

    expect($recorded->blood_type)->toBe('A')
        ->and($this->donor->fresh()->blood_type)->toBe('B')->and($this->donor->fresh()->rh_factor)->toBe('POSITIVE')
        ->and($recorded->timeline()->where('action', DonationAction::ScreeningResultRecorded)->sole()->details['donor_record'])->toContain('Not changed');

    // With no result on record newer than it, a late result replaces the record, and the old type is kept in the audit trail.
    $again = T::donor(T::profile('Again'), 'O', 'POSITIVE');
    $attempt = endedBeforeScreening($again);

    lateResult($attempt, ['blood_group' => 'AB-', 'occurred_at' => $attempt->ended_at->format('Y-m-d H:i:s')]);

    expect($again->fresh()->blood_type)->toBe('AB')
        ->and(Audit::query()->where('subject_type', 'donors')->where('subject_id', $again->getKey())->sole()->details)->toMatchArray(['from' => 'O+', 'to' => 'AB-']);
});
