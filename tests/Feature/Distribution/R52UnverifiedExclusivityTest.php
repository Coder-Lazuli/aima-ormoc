<?php

use App\Actions\BlockProfileAction;
use App\Actions\ChangeDonationTargetAction;
use App\Actions\RecordDonationStageAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BloodRequestStatus;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\RequestUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures as T;

/*
| R5.2 - a request made for an unverified facility belongs to the one donation
| that created it: nothing else may be pointed at it, and when that donation
| ends without collecting, its slots can never be filled and are cancelled.
*/

beforeEach(function (): void {
    T::seedReferenceData();

    $this->bank = T::facility('Ormoc Blood Bank');
    $this->staff = T::staff(T::user(T::profile('Clerk', 'Blood')), $this->bank, 'ADMINISTRATOR');
    $this->unverified = T::unverifiedFacility();
});

function startPaperAttempt(): array
{
    $attempt = app(StartDonationAttemptAction::class)->handle(
        T::donor(T::profile('Creator', 'Donor'.uniqid())),
        test()->bank,
        test()->staff,
        unverifiedRequest: [
            'from_unverified_bsf_id' => test()->unverified->getKey(),
            'physician' => 'Dr. Lorna Reyes',
            'patient_name' => 'Maria Santos',
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
        ],
    );

    return [$attempt, $attempt->request];
}

it('refuses to start another donor attempt toward an unverified facility request (R5.2)', function (): void {
    [, $request] = startPaperAttempt();

    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        T::donor(T::profile('Second', 'Donor')),
        $this->bank,
        $this->staff,
        requestId: $request->getKey(),
    ))->toThrow(ValidationException::class);
});

it('refuses to retarget another attempt onto an unverified facility request (R5.2)', function (): void {
    [, $request] = startPaperAttempt();

    $other = app(StartDonationAttemptAction::class)->handle(T::donor(T::profile('Other', 'Donor')), $this->bank, $this->staff);
    $other->update(['status' => DonationAttemptStatus::WaitingPhlebotomy, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE']);

    expect(fn () => app(ChangeDonationTargetAction::class)->handle(
        $other->fresh(),
        DonationAction::ChangeToRequested,
        ['details' => 'Wrong request', 'request_id' => $request->getKey()],
        $this->staff,
    ))->toThrow(ValidationException::class);
});

it('cancels the request slots when the bag collected for it expires before it was processed (R5.2, R4.2.8)', function (): void {
    $attempt = app(StartDonationAttemptAction::class)->handle(
        T::donor(T::profile('Unprocessed', 'Donor')),
        $this->bank,
        $this->staff,
        unverifiedRequest: [
            'from_unverified_bsf_id' => $this->unverified->getKey(),
            'physician' => 'Dr. Lorna Reyes',
            'patient_name' => 'Maria Santos',
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'slots' => [['component' => 'PACKED_RBC', 'quantity' => 1], ['component' => 'PLATELETS', 'quantity' => 1]],
        ],
    );

    $attempt->update(['status' => DonationAttemptStatus::WaitingPhlebotomy, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE']);
    $attempt = $attempt->fresh();
    $attempt = app(RecordDonationStageAction::class)->handle($attempt, DonationAction::Donated, [
        'collected_by' => ppl('Phlebotomist'), 'blood_type' => 'O', 'rh_factor' => 'POSITIVE', 'anticoagulant' => 'CPDA_1',
        'collection_path' => 'PROCESSING', 'volume_ml' => 450, 'min_temp_c' => 1, 'max_temp_c' => 6,
    ], $this->staff, baseVersion: $attempt->version);

    // Nobody processes the bag before it expires.
    BloodUnit::query()->whereKey($attempt->collected_blood_id)->update(['expiration' => now()->subDay()]);
    $this->artisan('blood-units:expire')->assertSuccessful();

    expect($attempt->request->units()->pluck('status')->unique()->all())->toBe([RequestUnitStatus::Cancelled])
        ->and($attempt->request->refresh()->status)->toBe(BloodRequestStatus::Cancelled);
});

it('refuses a paper request for a blood type other than the donor\'s own on record (R4.1, R5.2)', function (): void {
    $donor = T::donor(T::profile('Typed', 'Donor'));
    $donor->forceFill(['blood_type' => 'A', 'rh_factor' => 'POSITIVE'])->save();

    expect(fn () => app(StartDonationAttemptAction::class)->handle($donor, $this->bank, $this->staff, unverifiedRequest: [
        'from_unverified_bsf_id' => $this->unverified->getKey(),
        'physician' => 'Dr. Lorna Reyes',
        'patient_name' => 'Maria Santos',
        'blood_type' => 'O',
        'rh_factor' => 'NEGATIVE',
        'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
    ]))->toThrow(ValidationException::class);

    expect(BloodRequest::query()->count())->toBe(0);
});

it('moves a donation from one paper request to another, cancelling the first and refusing a repeat of it (R4.1, R5.2)', function (): void {
    [$attempt, $first] = startPaperAttempt();
    $another = T::unverifiedFacility('Second Outreach Station');
    $paper = fn (object $facility, array $overrides = []): array => [
        'details' => 'The other facility called first.',
        'paper_request' => [
            'from_unverified_bsf_id' => $facility->getKey(),
            'physician' => 'Dr. Lorna Reyes',
            'patient_name' => 'Maria Santos',
            'blood_type' => 'O',
            'rh_factor' => 'POSITIVE',
            'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
            ...$overrides,
        ],
    ];

    // The same facility, patient, type and components is not a change.
    expect(fn () => app(ChangeDonationTargetAction::class)->handle($attempt->fresh(), DonationAction::RequestChanged, $paper($this->unverified), $this->staff))
        ->toThrow(ValidationException::class);

    app(ChangeDonationTargetAction::class)->handle($attempt->fresh(), DonationAction::RequestChanged, $paper($another), $this->staff);

    // The first request belonged to this donation alone, so with the donation gone from it nothing can fill it.
    expect($attempt->fresh()->request_id)->not->toBe($first->getKey())
        ->and($first->units()->pluck('status')->unique()->all())->toBe([RequestUnitStatus::Cancelled])
        ->and($first->refresh()->status)->toBe(BloodRequestStatus::Cancelled);
});

it('refuses a paper request for a blood type other than the one the donor is known to have, when the target changes (R4.1, R5.2)', function (): void {
    $donor = T::donor(T::profile('Typed', 'Donor'));
    $donor->forceFill(['blood_type' => 'A', 'rh_factor' => 'POSITIVE'])->save();
    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $this->bank, $this->staff);

    expect(fn () => app(ChangeDonationTargetAction::class)->handle($attempt, DonationAction::ChangeToRequested, [
        'details' => 'Their patient needs it.',
        'paper_request' => [
            'from_unverified_bsf_id' => $this->unverified->getKey(),
            'physician' => 'Dr. Lorna Reyes',
            'patient_name' => 'Maria Santos',
            'blood_type' => 'O',
            'rh_factor' => 'NEGATIVE',
            'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
        ],
    ], $this->staff))->toThrow(ValidationException::class);

    // Nothing is left behind: no request, and the attempt keeps its target.
    expect(BloodRequest::query()->count())->toBe(0)
        ->and($attempt->fresh()->request_id)->toBeNull();
});

it('cancels the request slots when the creating donation is cancelled (R5.2)', function (): void {
    [$attempt, $request] = startPaperAttempt();

    app(RecordDonationStageAction::class)->handle($attempt, DonationAction::DonorCancelled, ['outcome_notes' => 'Donor left'], $this->staff);

    expect($request->units()->pluck('status')->all())->each->toBe(RequestUnitStatus::Cancelled)
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Cancelled);
});

it('cancels the request slots when the creating donor is deferred (R5.2)', function (): void {
    [$attempt, $request] = startPaperAttempt();

    app(RecordDonationStageAction::class)->handle($attempt, DonationAction::Deferred, ['outcome_notes' => 'Unwell', 'severity' => 'TEMPORARY', 'interviewed_by' => ppl('Dr I')], $this->staff);

    expect($request->units()->pluck('status')->all())->each->toBe(RequestUnitStatus::Cancelled)
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Cancelled);
});

it('cancels the request slots when the creating donation is redirected away (R5.2)', function (): void {
    [$attempt, $request] = startPaperAttempt();
    $attempt->update(['status' => DonationAttemptStatus::WaitingPhlebotomy, 'blood_type' => 'O', 'rh_factor' => 'POSITIVE']);

    app(ChangeDonationTargetAction::class)->handle(
        $attempt->fresh(),
        DonationAction::ChangeToWalkIn,
        ['details' => 'Donor prefers general stock'],
        $this->staff,
    );

    expect($attempt->refresh()->request_id)->toBeNull()
        ->and($request->refresh()->status)->toBe(BloodRequestStatus::Cancelled);
});

it('leaves an ordinary request alone when its attempt is cancelled (R5.2)', function (): void {
    $request = T::request($this->bank, $this->staff);
    T::requestUnit($request);
    $attempt = app(StartDonationAttemptAction::class)->handle(T::donor(T::profile('Plain', 'Donor')), $this->bank, $this->staff, requestId: $request->getKey());

    app(RecordDonationStageAction::class)->handle($attempt, DonationAction::DonorCancelled, ['outcome_notes' => 'Donor left'], $this->staff);

    // Another donor can still fill it.
    expect($request->refresh()->status)->toBe(BloodRequestStatus::Pending)
        ->and($request->units()->first()->status)->toBe(RequestUnitStatus::Pending);
});

it('cancels the request slots when the creating donor\'s profile is blocked, by a bank administrator or an app administrator (R5.2, R2.2)', function (): void {
    foreach ([fn () => $this->staff->user, fn () => User::factory()->withAppAdmin()->create()] as $blocker) {
        [$attempt, $request] = startPaperAttempt();

        // The donor holds an account, which is what puts them within an app administrator's reach.
        User::factory()->create(['profile_id' => $attempt->donor->profile_id]);

        app(BlockProfileAction::class)->handle($attempt->donor->profile->fresh(), $blocker(), null);

        expect($attempt->fresh()->status)->toBe(DonationAttemptStatus::DonorCancelled)
            ->and($request->units()->pluck('status')->all())->each->toBe(RequestUnitStatus::Cancelled)
            ->and($request->refresh()->status)->toBe(BloodRequestStatus::Cancelled);
    }
});
