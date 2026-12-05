<?php

use App\Actions\ChangeDonationTargetAction;
use App\Actions\ProcessComponentAction;
use App\Actions\RecordDonationStageAction;
use App\Actions\RecordRequestUnitProgressAction;
use App\Actions\RecordScreeningResultAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\RequestUnitAction;
use App\Enums\RequestUnitStatus;
use App\Filament\Facility\Resources\DonationAttempts\DonationStageForms;
use App\Models\BloodUnit;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\Notification;
use App\Models\NotificationAudience;
use App\Services\Donations\DonationTargetService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\BloodUnitFixtures;
use Tests\Support\DonationAttemptTestSupport as T;

beforeEach(function (): void {});

afterEach(function (): void {});

function walkToPhlebotomy(DonationAttempt $attempt, $staff, string $bloodGroup = 'O+'): DonationAttempt
{
    $rhFactor = str_ends_with($bloodGroup, '+') ? 'POSITIVE' : 'NEGATIVE';
    $bloodType = substr($bloodGroup, 0, -1);

    foreach ([
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Interviewer')]],
        [DonationAction::PassedPhysicalExamination, [
            'examined_by' => ppl('Examiner'),
            'blood_pressure_mmhg' => '120/80',
            'temperature_c' => '36.5',
            'pulse_rate_bpm' => 72,
            'weight_kg' => 60.5,
        ]],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Checkup')]],
        [DonationAction::PassedInitialScreening, [
            'screened_by' => ppl('Screening'),
            'blood_type' => $bloodType,
            'rh_factor' => $rhFactor,
            'hemoglobin' => '14.5',
        ]],
    ] as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle(
            $attempt,
            $action,
            $data,
            $staff,
            baseVersion: $attempt->version,
        );
    }

    return $attempt;
}

function phlebotomyInput(string $path = 'PROCESSING'): array
{
    return [
        'collected_by' => ppl('Phlebotomist'),
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'anticoagulant' => 'CPDA_1',
        'collection_path' => $path,
        'volume_ml' => 450,
        'min_temp_c' => 1,
        'max_temp_c' => 6,
        'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
    ];
}

/** R4.2.1 helpers: start a request-bound attempt and walk it to phlebotomy. */
function startRequestAttempt($donor, $bank, $staff, $requestId): DonationAttempt
{
    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $bank,
        actor: $staff,
        requestId: $requestId,
    );

    return walkToPhlebotomy($attempt, $staff);
}

function donate(DonationAttempt $attempt, $staff, string $path = 'PROCESSING'): DonationAttempt
{
    return app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Donated,
        phlebotomyInput($path),
        $staff,
        baseVersion: $attempt->version,
    );
}

it('binds a request as a whole at intake without touching any slot', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Requesting Bank');
    $staff = T::staff($user, $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request);

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $bank,
        actor: $staff,
        requestId: $request->getKey(),
    );

    // R4.1: bound to the request as a whole; no slot is claimed at intake.
    expect($attempt->request_id)->toBe($request->getKey())
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($slot->fresh()->timeline()->count())->toBe(0);

    expect($attempt->timeline()->first()->details['target'])->toBe([
        'type' => 'REQUESTED',
        'request_id' => $request->getKey(),
    ]);
});

it('rejects a requested attempt against a request that is no longer pending', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Requesting Bank');
    $staff = T::staff($user, $bank);
    $request = T::request($bank, $staff);
    T::requestUnit($request);

    $request->update(['status' => 'UNITS_ON_SITE']);

    // R4.1/R5.1: a new REQUESTED attempt may only target a PENDING request.
    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $bank,
        actor: $staff,
        requestId: $request->getKey(),
    ))->toThrow(ValidationException::class);
});

it('allows several donors to attempt toward the same request', function (): void {
    // R5.1: donors attempting toward a request are explicitly not capped at
    // its slot count, so an existing attempt never blocks another donor.
    $bank = T::facility('Requesting Bank');
    $staff = T::staff(T::user(T::profile('Owner')), $bank);
    $request = T::request($bank, $staff);
    T::requestUnit($request);

    foreach (['First', 'Second'] as $name) {
        $donor = T::donor(T::profile($name));

        $attempt = app(StartDonationAttemptAction::class)->handle(
            donor: $donor,
            bloodBank: $bank,
            actor: $staff,
            requestId: $request->getKey(),
        );

        expect($attempt->request_id)->toBe($request->getKey());
    }

    expect(DonationAttempt::query()->where('request_id', $request->getKey())->count())->toBe(2);
});

it('links an open whole-blood slot immediately on the quarantine collection path', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Requesting Bank');
    $staff = T::staff($user, $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');

    $attempt = startRequestAttempt($donor, $bank, $staff, $request->getKey());
    $attempt = donate($attempt, $staff, 'QUARANTINED');

    $unit = BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail();

    // R4.2.1: the match is guaranteed on this path and happens in the same
    // transaction as COLLECTED, before the screening result is even known.
    expect($unit->status)->toBe(BloodUnitStatus::Quarantined)
        ->and($unit->request_id)->toBe($request->getKey())
        ->and($unit->request_unit_id)->toBe($slot->getKey())
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::ScreeningUnit)
        ->and($slot->fresh()->handling_bsf_verified_id)->toBe($bank->getKey())
        ->and($slot->fresh()->timeline()->pluck('action')->map(fn ($a): string => $a->value)->all())
        ->toContain(RequestUnitAction::ScreeningUnit->value)
        ->and($unit->isReserved())->toBeTrue();
});

it('carries the request onto the unit on the processing path without claiming a slot', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Requesting Bank');
    $staff = T::staff($user, $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'PACKED_RBC');

    $attempt = donate(
        startRequestAttempt($donor, $bank, $staff, $request->getKey()),
        $staff,
    );

    $unit = BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail();

    // R4.2.1: request_id rides along on this path too. Only the slot binding
    // waits for processing to finish (R4.2.2).
    expect($unit->status)->toBe(BloodUnitStatus::Processing)
        ->and($unit->request_id)->toBe($request->getKey())
        ->and($unit->request_unit_id)->toBeNull()
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending);
});

/** A walk-in for another facility's stock, walked to phlebotomy; the destination has staff, one suspended. */
function walkInForAnotherFacility(): array
{
    $collectingProfile = T::profile('Collecting');
    $donor = T::donor($collectingProfile);
    $collectingBank = T::facility('Collecting Bank');
    $collectingStaff = T::staff(T::user($collectingProfile), $collectingBank);
    $destinationBank = T::facility('Destination Bank');
    $destinationUser = T::user(T::profile('Destination'));
    T::staff($destinationUser, $destinationBank);
    $destinationAdminUser = T::user(T::profile('Destination Admin'));
    T::staff($destinationAdminUser, $destinationBank, 'ADMINISTRATOR');
    $suspendedUser = T::user(T::profile('Suspended Destination'));
    T::staff($suspendedUser, $destinationBank)->update(['suspended' => true]);

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $collectingBank,
        actor: $collectingStaff,
        walkinIntendedBsfId: $destinationBank->bsf_id,
    );

    return [walkToPhlebotomy($attempt, $collectingStaff), $collectingStaff, $destinationBank, [$destinationUser, $destinationAdminUser, $suspendedUser]];
}

it('reserves a cross-facility walk-in at collection and tells the destination nothing until the unit is stored (R4.1, R4.2.4)', function (): void {
    [$attempt, $staff, $destinationBank, [$user, $admin, $suspended]] = walkInForAnotherFacility();

    expect($attempt->walkin_intended_bsf_id)->toBe($destinationBank->bsf_id)
        ->and($attempt->timeline()->first()->details['target'])->toBe([
            'type' => 'WALK_IN_OTHER_FACILITY',
            'facility_id' => $destinationBank->bsf_id,
        ]);

    $attempt = donate($attempt, $staff, 'QUARANTINED');
    $unit = BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail();

    expect($unit->destination_bsf_id)->toBe($destinationBank->bsf_id)
        ->and($unit->status)->toBe(BloodUnitStatus::Quarantined)
        ->and($unit->timeline()->where('action', BloodUnitAction::Reserved)->exists())->toBeTrue()
        ->and(Notification::query()->count())->toBe(0);

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'PASSED'], $staff);

    $notification = Notification::query()->firstOrFail();

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and(Notification::query()->count())->toBe(1)
        ->and(NotificationAudience::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(NotificationAudience::query()->where('user_id', $admin->getKey())->count())->toBe(1)
        ->and(NotificationAudience::query()->where('user_id', $suspended->getKey())->count())->toBe(0)
        ->and($notification->notification)->toEqualCanonicalizing([
            'blood_unit_ids' => [$unit->getKey()],
            'donation_attempt_id' => $attempt->getKey(),
            // R4.2.10: the unit was put in a batch for the facility at collection, which the notice names.
            'blood_batch_id' => $unit->fresh()->batch_id,
        ])
        ->and(DB::table('audits')->count())->toBe(0);
});

it('reserves every component a walk-in for another facility yields, and tells it once with them listed (R4.1, R4.2.2, R4.2.4)', function (): void {
    [$attempt, $staff, $destinationBank] = walkInForAnotherFacility();

    $attempt = donate($attempt, $staff, 'PROCESSING');
    $root = BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail();

    $components = app(ProcessComponentAction::class)->handle($root, ['components' => [
        ['component' => 'PACKED_RBC', 'additive_solution' => 'NONE', 'volume_ml' => 250, 'min_temp_c' => 2, 'max_temp_c' => 6],
        ['component' => 'PLATELETS', 'volume_ml' => 50, 'min_temp_c' => 20, 'max_temp_c' => 24],
    ]], $staff);

    // The bag's reservation moved on to what it yielded; nobody is told before they are stored.
    expect($root->fresh()->destination_bsf_id)->toBeNull()
        ->and($components->pluck('destination_bsf_id')->unique()->all())->toBe([$destinationBank->bsf_id])
        ->and($components->every(fn (BloodUnit $unit): bool => $unit->timeline()->where('action', BloodUnitAction::Reserved)->exists()))->toBeTrue()
        ->and(Notification::query()->count())->toBe(0);

    app(RecordScreeningResultAction::class)->handle($root->fresh(), ['result' => 'PASSED'], $staff);

    expect(Notification::query()->count())->toBe(1)
        ->and(Notification::query()->first()->notification['blood_unit_ids'])
        ->toEqualCanonicalizing($components->map(fn (BloodUnit $unit): string => $unit->getKey())->all());
});

it('sets a donation for an unverified facility\'s stock aside as it does for a verified one, and tells nobody (R4.1, R4.2.7)', function (): void {
    $profile = T::profile('Outside');
    $bank = T::facility('Collecting Bank');
    $staff = T::staff(T::user($profile), $bank);
    $outside = BloodUnitFixtures::unverifiedFacility();

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: T::donor($profile),
        bloodBank: $bank,
        actor: $staff,
        walkinIntendedBsfId: $outside->bsf_id,
    );

    $attempt = donate(walkToPhlebotomy($attempt, $staff), $staff, 'QUARANTINED');
    $unit = BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail();

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'PASSED'], $staff);

    expect($unit->fresh()->destination_bsf_id)->toBe($outside->bsf_id)
        ->and($unit->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and(Notification::query()->count())->toBe(0);
});

it('refuses an unverified facility that has since been verified as the destination of a donation (R3.2, R4.1)', function (): void {
    $profile = T::profile('Frozen');
    $bank = T::facility('Collecting Bank');
    $staff = T::staff(T::user($profile), $bank);
    $frozen = BloodUnitFixtures::unverifiedFacility();
    $frozen->update(['promoted_to_bsf_verified_id' => T::facility('Now Verified')->getKey(), 'promoted_at' => now()]);

    expect(fn () => app(StartDonationAttemptAction::class)->handle(donor: T::donor($profile), bloodBank: $bank, actor: $staff, walkinIntendedBsfId: $frozen->bsf_id))
        ->toThrow(ValidationException::class);
});

it('collects the way the facility asked, whatever the collection form sends (R4.1)', function (string $asked, string $sent, BloodUnitStatus $status): void {
    $profile = T::profile('Asked');
    $bank = T::facility('Collecting Bank');
    $staff = T::staff(T::user($profile), $bank);
    $destination = T::facility('Destination Bank');

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: T::donor($profile),
        bloodBank: $bank,
        actor: $staff,
        walkinIntendedBsfId: $destination->bsf_id,
        walkinCollectionPath: $asked,
        walkinBloodGroup: 'AB-',
    );

    expect($attempt)->walkin_collection_path->toBe($asked)
        ->walkin_blood_type->toBe('AB')
        ->walkin_rh_factor->toBe('NEGATIVE');

    $attempt = donate(walkToPhlebotomy($attempt, $staff), $staff, $sent);

    expect(BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail()->status)->toBe($status);
})->with([
    'processing asked, whole blood sent' => ['PROCESSING', 'QUARANTINED', BloodUnitStatus::Processing],
    'whole blood asked, processing sent' => ['QUARANTINED', 'PROCESSING', BloodUnitStatus::Quarantined],
]);

it('refuses a collection or a blood type asked for by no other facility, or one that is not a choice (R4.1)', function (?string $path, ?string $group, bool $facility): void {
    $profile = T::profile('Refused');
    $bank = T::facility('Collecting Bank');
    $staff = T::staff(T::user($profile), $bank);

    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        donor: T::donor($profile),
        bloodBank: $bank,
        actor: $staff,
        walkinIntendedBsfId: $facility ? T::facility('Destination Bank')->bsf_id : null,
        walkinCollectionPath: $path,
        walkinBloodGroup: $group,
    ))->toThrow(ValidationException::class);

    expect(DonationAttempt::query()->count())->toBe(0);
})->with([
    'a collection with no facility' => ['PROCESSING', null, false],
    'a blood type with no facility' => [null, 'O+', false],
    'a collection that is not a choice' => ['STORED', null, true],
    'a blood type that is not a choice' => ['PROCESSING', 'X+', true],
]);
it('drops what another facility asked for when the target moves back to this blood bank (R4.1)', function (): void {
    $profile = T::profile('Moved');
    $bank = T::facility('Collecting Bank');
    $staff = T::staff(T::user($profile), $bank);

    $attempt = walkToPhlebotomy(app(StartDonationAttemptAction::class)->handle(
        donor: T::donor($profile),
        bloodBank: $bank,
        actor: $staff,
        walkinIntendedBsfId: T::facility('Destination Bank')->bsf_id,
        walkinCollectionPath: 'QUARANTINED',
        walkinBloodGroup: 'B+',
    ), $staff);

    $attempt = app(ChangeDonationTargetAction::class)->handle(
        attempt: $attempt,
        action: DonationAction::ChangeToWalkIn,
        data: ['details' => 'The donor wants it kept here instead.', 'walkin_intended_bsf_id' => null],
        actor: $staff,
        baseVersion: $attempt->version,
    );

    expect($attempt)
        ->walkin_intended_bsf_id->toBeNull()
        ->walkin_collection_path->toBeNull()
        ->walkin_blood_type->toBeNull()
        ->walkin_rh_factor->toBeNull();
});
it('tells the destination nothing when the screening of its units fails (R4.2.4)', function (): void {
    [$attempt, $staff] = walkInForAnotherFacility();

    $attempt = donate($attempt, $staff, 'QUARANTINED');
    $unit = BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail();

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED', 'reactive' => ['hbsag']], $staff);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and(Notification::query()->count())->toBe(0);
});
it('switches a request-linked attempt to a different request without releasing a slot', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Changing Bank');
    $staff = T::staff($user, $bank);
    $originalRequest = T::request($bank, $staff);
    $originalSlot = T::requestUnit($originalRequest);
    $replacementRequest = T::request($bank, $staff);
    $replacementSlot = T::requestUnit($replacementRequest);

    $attempt = startRequestAttempt($donor, $bank, $staff, $originalRequest->getKey());

    $attempt = app(ChangeDonationTargetAction::class)->handle(
        attempt: $attempt,
        action: DonationAction::RequestChanged,
        data: [
            'request_id' => $replacementRequest->getKey(),
            'details' => 'The donor was screened for the replacement request target.',
        ],
        actor: $staff,
        baseVersion: $attempt->version,
    );

    // R4.1: no slot was ever held, so both slots remain untouched.
    expect($attempt->request_id)->toBe($replacementRequest->getKey())
        ->and($originalSlot->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($replacementSlot->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($attempt->timeline()->latest('id')->first()->action)->toBe(DonationAction::RequestChanged);
});

it('rejects unpublished requests from another facility', function (): void {
    $donor = T::donor(T::profile('Donor'));
    $collectingBank = T::facility('Collecting Bank');
    $staff = T::staff(T::user(T::profile('Collecting Staff')), $collectingBank);
    $requestingBank = T::facility('Requesting Bank');
    $requestingStaff = T::staff(T::user(T::profile('Requesting Staff')), $requestingBank);
    $request = T::request($requestingBank, $requestingStaff);
    T::requestUnit($request);

    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $collectingBank,
        actor: $staff,
        requestId: $request->getKey(),
    ))->toThrow(ValidationException::class, 'not available');

    expect(DonationAttempt::query()->count())->toBe(0);
});

it('allows a published request from another facility', function (): void {
    $donor = T::donor(T::profile('Donor'));
    $collectingBank = T::facility('Collecting Bank');
    $staff = T::staff(T::user(T::profile('Collecting Staff')), $collectingBank);
    $requestingBank = T::facility('Requesting Bank');
    $requestingStaff = T::staff(T::user(T::profile('Requesting Staff')), $requestingBank);
    $request = T::request($requestingBank, $requestingStaff, published: true);
    T::requestUnit($request);

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $collectingBank,
        actor: $staff,
        requestId: $request->getKey(),
    );

    expect($attempt->request_id)->toBe($request->getKey());
});

it('rejects the collecting facility as a cross-facility destination', function (): void {
    $donor = T::donor(T::profile('Donor'));
    $bank = T::facility('Own Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);

    expect(fn () => app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $bank,
        actor: $staff,
        walkinIntendedBsfId: $bank->bsf_id,
    ))->toThrow(ValidationException::class, 'Choose another facility');
});

it('rejects a blank target-change reason without changing the target', function (): void {
    $donor = T::donor(T::profile('Donor'));
    $bank = T::facility('Changing Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $request = T::request($bank, $staff);
    T::requestUnit($request);
    $attempt = walkToPhlebotomy(
        app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff),
        $staff,
    );

    expect(fn () => app(ChangeDonationTargetAction::class)->handle(
        attempt: $attempt,
        action: DonationAction::ChangeToRequested,
        data: [
            'request_id' => $request->getKey(),
            'details' => '   ',
        ],
        actor: $staff,
        baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class);

    expect($attempt->fresh()->request_id)->toBeNull();
});

it('rejects an incompatible requested target and keeps the original target', function (): void {
    $donor = T::donor(T::profile('Donor'));
    $bank = T::facility('Changing Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $request = T::request($bank, $staff, 'A', 'POSITIVE');
    T::requestUnit($request);
    $attempt = walkToPhlebotomy(
        app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff),
        $staff,
    );

    expect(fn () => app(ChangeDonationTargetAction::class)->handle(
        attempt: $attempt,
        action: DonationAction::ChangeToRequested,
        data: [
            'request_id' => $request->getKey(),
            'details' => 'Screening found a different type.',
        ],
        actor: $staff,
        baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class, 'cannot give toward this request');

    expect($attempt->fresh()->request_id)->toBeNull();
});

it('accepts a requested target only for a donor of exactly the request\'s blood type and Rh (R4.1)', function (string $component, string $donorType, string $donorRh, bool $accepted): void {
    $donor = T::donor(T::profile('Donor'), $donorType, $donorRh);
    $bank = T::facility('Changing Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $request = T::request($bank, $staff, 'A', 'POSITIVE');
    T::requestUnit($request, $component);

    $start = fn () => app(StartDonationAttemptAction::class)->handle(donor: $donor, bloodBank: $bank, actor: $staff, requestId: $request->getKey());

    if ($accepted) {
        expect($start()->request_id)->toBe($request->getKey());

        return;
    }

    expect($start)->toThrow(ValidationException::class, 'cannot give toward this request');
})->with([
    'whole blood, the same type and Rh' => ['WHOLE_BLOOD', 'A', 'POSITIVE', true],
    'red cells, the same type and Rh' => ['PACKED_RBC', 'A', 'POSITIVE', true],
    'platelets, the same type and Rh' => ['PLATELETS', 'A', 'POSITIVE', true],
    'plasma, the same type and Rh' => ['FRESH_FROZEN_PLASMA', 'A', 'POSITIVE', true],
    'red cells from another ABO group' => ['PACKED_RBC', 'O', 'POSITIVE', false],
    'red cells from another Rh' => ['PACKED_RBC', 'A', 'NEGATIVE', false],
    'plasma from another Rh' => ['FRESH_FROZEN_PLASMA', 'A', 'NEGATIVE', false],
    'platelets from another ABO group' => ['PLATELETS', 'B', 'POSITIVE', false],
]);
it('refuses a second link onto a slot that is no longer open', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Requesting Bank');
    $staff = T::staff($user, $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');

    $firstAtPhlebotomy = startRequestAttempt($donor, $bank, $staff, $request->getKey());
    $second = startRequestAttempt(T::donor(T::profile('Second')), $bank, $staff, $request->getKey());

    $first = donate($firstAtPhlebotomy, $staff, 'QUARANTINED');

    // R5.2: once a unit is linked the slot is SCREENING_UNIT and can never
    // accept a competing unit. The other donor's collection is refused with the reason (B93).
    expect(fn () => donate($second, $staff, 'QUARANTINED'))
        ->toThrow(ValidationException::class, 'has no slots left waiting for blood');

    expect($slot->fresh()->status)->toBe(RequestUnitStatus::ScreeningUnit)
        ->and(BloodUnit::query()->count())->toBe(1)
        ->and($first->fresh()->collected_blood_id)->not->toBeNull()
        ->and($second->fresh()->status)->toBe(DonationAttemptStatus::WaitingPhlebotomy)
        ->and($second->fresh()->collected_blood_id)->toBeNull();
});

it('does not pass initial screening or collection while the request cannot take the blood, but still records a failure (R4.1, B93)', function (string $reason): void {
    $bank = T::facility('Collecting Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $asker = T::facility('Asking Bank');
    $request = T::request($asker, T::staff(T::user(T::profile('Asker')), $asker), 'O', 'POSITIVE', published: true);
    $slot = T::requestUnit($request, 'PACKED_RBC');
    $start = fn (string $name) => app(StartDonationAttemptAction::class)->handle(T::donor(T::profile($name), 'O', 'POSITIVE'), $bank, $staff, requestId: $request->getKey());

    $atScreening = $start('Screened');
    $atCollection = walkToPhlebotomy($start('Collected'), $staff);

    match ($reason) {
        'the request is no longer pending' => $request->update(['status' => BloodRequestStatus::Cancelled]),
        'the facility that asked is suspended' => BsfVerified::query()->whereKey($asker->getKey())->update(['status' => BsfStatus::Suspended->value]),
        'no slot is left waiting for blood' => $slot->update(['status' => RequestUnitStatus::ScreeningUnit]),
        'the donor\'s blood type is not the request\'s' => $request->update(['blood_type' => 'A']),
    };

    $record = fn (DonationAttempt $attempt, DonationAction $action, array $data = []) => app(RecordDonationStageAction::class)->handle(
        $attempt->fresh(), $action, $data, $staff, baseVersion: $attempt->fresh()->version,
    );

    // The stages about the donor are not held back.
    $atScreening = $record($atScreening, DonationAction::PassedInterview, ['interviewed_by' => ppl('Interviewer')]);
    $atScreening = $record($atScreening, DonationAction::PassedPhysicalExamination, [
        'examined_by' => ppl('Examiner'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => '36.5',
        'pulse_rate_bpm' => 72, 'weight_kg' => 60.5,
    ]);
    $atScreening = $record($atScreening, DonationAction::PassedCheckup, ['checked_up_by' => ppl('Checkup')]);
    expect($atScreening->status)->toBe(DonationAttemptStatus::WaitingInitialScreening);

    // The two that depend on the target are refused, in words that say why.
    $screening = ['screened_by' => ppl('Screening'), 'blood_type' => 'O', 'rh_factor' => 'POSITIVE', 'hemoglobin' => '14.5'];

    expect(fn () => $record($atScreening, DonationAction::PassedInitialScreening, $screening))->toThrow(ValidationException::class, 'Change the target to continue')
        ->and(fn () => $record($atCollection, DonationAction::Donated, phlebotomyInput('PROCESSING')))->toThrow(ValidationException::class, 'Change the target to continue')
        ->and($atScreening->fresh()->status)->toBe(DonationAttemptStatus::WaitingInitialScreening)
        ->and($atCollection->fresh()->status)->toBe(DonationAttemptStatus::WaitingPhlebotomy);

    // A failed result is a deferral, recorded whatever the request is doing.
    $deferral = ['severity' => 'TEMPORARY', 'outcome_notes' => 'Unwell', 'amount' => 3, 'unit' => 'months'];

    expect($record($atScreening, DonationAction::Deferred, $deferral + ['screened_by' => ppl('Screening')])->status)->toBe(DonationAttemptStatus::Deferred)
        ->and($record($atCollection, DonationAction::Deferred, $deferral + ['collected_by' => ppl('Dr C')])->status)->toBe(DonationAttemptStatus::Deferred);
})->with([
    'the request is no longer pending',
    'the facility that asked is suspended',
    'no slot is left waiting for blood',
    'the donor\'s blood type is not the request\'s',
]);

it('changes the target at an early stage, before the donor\'s blood type is known, and refuses it once the attempt has ended (R4.1)', function (): void {
    $donor = T::donor(T::profile('Donor'));
    $bank = T::facility('Changing Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $request = T::request($bank, $staff);
    T::requestUnit($request);
    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);
    $attempt->donor->update(['blood_type' => null, 'rh_factor' => null]);

    $changed = app(ChangeDonationTargetAction::class)->handle(
        attempt: $attempt,
        action: DonationAction::ChangeToRequested,
        data: ['request_id' => $request->getKey(), 'details' => 'Meant for this request all along.'],
        actor: $staff,
        baseVersion: $attempt->version,
    );

    expect($changed->request_id)->toBe($request->getKey())
        ->and($changed->status)->toBe(DonationAttemptStatus::WaitingInterview);

    $changed->update(['status' => DonationAttemptStatus::DonorCancelled, 'ended_at' => now()]);

    expect(fn () => app(ChangeDonationTargetAction::class)->handle(
        attempt: $changed->refresh(),
        action: DonationAction::ChangeToWalkIn,
        data: ['details' => 'Too late to change target.'],
        actor: $staff,
        baseVersion: $changed->version,
    ))->toThrow(ValidationException::class, 'in progress');
});

it('moves an attempt to another facility\'s stock with how the blood is kept and the type wanted, at any stage (R4.1)', function (): void {
    $donor = T::donor(T::profile('Donor'));
    $donor->update(['blood_type' => null, 'rh_factor' => null]);
    $bank = T::facility('Changing Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $peer = T::facility('Receiving Bank');
    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);

    foreach ([['PROCESSING', null], ['QUARANTINED', 'AB-']] as [$path, $group]) {
        $attempt = app(ChangeDonationTargetAction::class)->handle(
            attempt: $attempt,
            action: DonationAction::ChangeToWalkIn,
            data: ['walkin_intended_bsf_id' => $peer->bsf_id, 'walkin_collection_path' => $path, 'walkin_blood_group' => $group ?? 'ANY', 'details' => 'The facility asked.'],
            actor: $staff,
            baseVersion: $attempt->version,
        );
    }

    expect($attempt->walkin_intended_bsf_id)->toBe($peer->bsf_id)
        ->and($attempt->walkin_collection_path)->toBe('QUARANTINED')
        ->and($attempt->walkin_blood_type)->toBe('AB')
        ->and($attempt->walkin_rh_factor)->toBe('NEGATIVE');

    expect(fn () => app(ChangeDonationTargetAction::class)->handle(
        attempt: $attempt,
        action: DonationAction::ChangeToWalkIn,
        data: ['walkin_intended_bsf_id' => $peer->bsf_id, 'walkin_blood_group' => 'X+', 'details' => 'Bad type.'],
        actor: $staff,
        baseVersion: $attempt->version,
    ))->toThrow(ValidationException::class);
});

it('records the type the facility asked for at screening, whatever the form sends, and not at all asked of a donor with a type (R4.1)', function (): void {
    $donor = T::donor(T::profile('Donor'));
    $donor->update(['blood_type' => null, 'rh_factor' => null]);
    $bank = T::facility('Screening Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $peer = T::facility('Receiving Bank');

    $attempt = app(StartDonationAttemptAction::class)->handle(
        donor: $donor,
        bloodBank: $bank,
        actor: $staff,
        walkinIntendedBsfId: $peer->bsf_id,
        walkinCollectionPath: 'PROCESSING',
        walkinBloodGroup: 'B-',
    );

    expect(app(DonationTargetService::class)->wantedBloodGroup($attempt))->toBe('B-');

    $attempt = walkToPhlebotomy($attempt, $staff);

    // The screening data carried O+, but the type the facility asked for is the one recorded.
    expect($attempt->blood_type)->toBe('B')->and($attempt->rh_factor)->toBe('NEGATIVE');
});

it('fixes initial screening to the blood request\'s type: passing confirms it, whatever the form sends, and the donor with none on record is given it (R4.1, B29)', function (): void {
    $bank = T::facility('Screening Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $request = T::request($bank, $staff, 'A', 'NEGATIVE');
    T::requestUnit($request, 'PACKED_RBC');

    $untyped = T::donor(T::profile('Untyped'));
    $untyped->update(['blood_type' => null, 'rh_factor' => null]);

    $attempt = app(StartDonationAttemptAction::class)->handle(donor: $untyped, bloodBank: $bank, actor: $staff, requestId: $request->getKey());

    expect(app(DonationTargetService::class)->wantedBloodGroup($attempt))->toBe('A-');

    // The form sends O+, but the box is fixed: the screening confirms the request's A-, and nothing is held.
    $attempt = walkToPhlebotomy($attempt, $staff);

    expect($attempt->fresh()->blood_type)->toBe('A')->and($attempt->fresh()->rh_factor)->toBe('NEGATIVE')
        ->and($untyped->fresh()->blood_type)->toBe('A')
        ->and(app(DonationTargetService::class)->blockedReason($attempt->fresh()))->toBeNull();
});

it('takes the collection path from a blood request that has slots for only one path, whatever the form sends (R4.1, R4.2.1)', function (): void {
    $bank = T::facility('Collecting Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);

    $wholeOnly = T::request($bank, $staff);
    $wholeSlot = T::requestUnit($wholeOnly, 'WHOLE_BLOOD');
    $platelets = T::request($bank, $staff);
    T::requestUnit($platelets, 'PLATELETS');

    // Whole-blood slots only: the blood is kept whole and takes the slot, though processing was sent.
    $first = donate(startRequestAttempt(T::donor(T::profile('First')), $bank, $staff, $wholeOnly->getKey()), $staff, 'PROCESSING');

    expect($first->collectedBlood->status)->toBe(BloodUnitStatus::Quarantined)
        ->and($wholeSlot->fresh()->status)->toBe(RequestUnitStatus::ScreeningUnit);

    // Component slots only: the blood is processed, though keeping it whole was sent.
    $second = donate(startRequestAttempt(T::donor(T::profile('Second')), $bank, $staff, $platelets->getKey()), $staff, 'QUARANTINED');

    expect($second->collectedBlood->status)->toBe(BloodUnitStatus::Processing);
});

it('names the collection path the target decides, and leaves it to staff when the request has slots for both (R4.1)', function (): void {
    $bank = T::facility('Collecting Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);

    $request = T::request($bank, $staff);
    T::requestUnit($request, 'WHOLE_BLOOD');
    $attempt = fn () => DonationAttempt::query()->where('request_id', $request->getKey())->latest('id')->first();

    app(StartDonationAttemptAction::class)->handle(donor: T::donor(T::profile('One')), bloodBank: $bank, actor: $staff, requestId: $request->getKey());
    expect(DonationStageForms::lockedCollectionPath($attempt()))->toBe('QUARANTINED');

    T::requestUnit($request, 'PLATELETS');
    expect(DonationStageForms::lockedCollectionPath($attempt()))->toBeNull();

    $facility = app(StartDonationAttemptAction::class)->handle(
        donor: T::donor(T::profile('Two')),
        bloodBank: $bank,
        actor: $staff,
        walkinIntendedBsfId: T::facility('Receiving Bank')->bsf_id,
        walkinCollectionPath: 'QUARANTINED',
    );
    expect(DonationStageForms::lockedCollectionPath($facility))->toBe('QUARANTINED');
});

it('refuses a suspended or decommissioned facility as the destination of a donation (R3.1, R4.1)', function (string $status): void {
    $donor = T::donor(T::profile('Donor'));
    $bank = T::facility('Collecting Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $peer = T::facility('Receiving Bank');
    DB::table('bsf_verified')->where('id', $peer->getKey())->update(['status' => $status]);

    $start = fn () => app(StartDonationAttemptAction::class)->handle(donor: $donor, bloodBank: $bank, actor: $staff, walkinIntendedBsfId: $peer->bsf_id);

    expect($start)->toThrow(ValidationException::class);
})->with(['SUSPENDED', 'DECOMMISSIONED']);

it('rejects a stale target change without changing the target', function (): void {
    $donor = T::donor(T::profile('Donor'));
    $bank = T::facility('Changing Bank');
    $staff = T::staff(T::user(T::profile('Staff')), $bank);
    $request = T::request($bank, $staff);
    T::requestUnit($request);
    $attempt = walkToPhlebotomy(
        app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff),
        $staff,
    );

    expect(fn () => app(ChangeDonationTargetAction::class)->handle(
        attempt: $attempt,
        action: DonationAction::ChangeToRequested,
        data: [
            'request_id' => $request->getKey(),
            'details' => 'Screening confirmed the revised target.',
        ],
        actor: $staff,
        baseVersion: $attempt->version - 1,
    ))->toThrow(ValidationException::class, 'modified by another user');

    expect($attempt->fresh()->request_id)->toBeNull();
});

it('rejects duplicate request-unit donor progress events', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Progress Bank');
    $staff = T::staff($user, $bank);
    $request = T::request($bank, $staff);
    $requestUnit = T::requestUnit($request);

    donate(
        startRequestAttempt($donor, $bank, $staff, $request->getKey()),
        $staff,
        'QUARANTINED',
    );

    // R5.2: SCREENING_UNIT only ever follows an open PENDING slot.
    expect(fn () => app(RecordRequestUnitProgressAction::class)->handle(
        requestUnit: $requestUnit,
        action: RequestUnitAction::ScreeningUnit,
        actor: $staff,
    ))->toThrow(ValidationException::class, 'cannot accept this progress event');
});

it('honors the quarantine collection decision without reserving an un-targeted unit', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Quarantine Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);
    $attempt = walkToPhlebotomy($attempt, $staff);
    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Donated,
        phlebotomyInput('QUARANTINED'),
        $staff,
        baseVersion: $attempt->version,
    );

    $unit = BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail();

    expect($unit->status->value)->toBe('QUARANTINED')
        ->and($unit->timeline()->where('action', BloodUnitAction::Reserved)->exists())->toBeFalse()
        ->and(Notification::query()->count())->toBe(0);
});

it('does not notify when a requested unit is reserved for the collecting facility', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Own Facility');
    $staff = T::staff($user, $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');

    donate(
        startRequestAttempt($donor, $bank, $staff, $request->getKey()),
        $staff,
        'QUARANTINED',
    );

    // R4.2.7: a same-facility link does not notify, since the facility
    // already knows about its own inventory.
    expect(Notification::query()->count())->toBe(0)
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::ScreeningUnit)
        ->and($slot->fresh()->handling_bsf_verified_id)->toBe($bank->getKey());
});

it('rolls back the screening result when the incoming notification cannot be created (R4.2.4)', function (): void {
    [$attempt, $staff] = walkInForAnotherFacility();

    $attempt = donate($attempt, $staff, 'QUARANTINED');
    $unit = BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail();

    DB::table('notification_types')->where('code', 'INCOMING_UNIT_RESERVED')->delete();

    expect(fn () => app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'PASSED'], $staff))
        ->toThrow(RuntimeException::class, 'Unknown notification type');

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::Quarantined)
        ->and($unit->fresh()->timeline()->where('action', BloodUnitAction::PassedScreening)->exists())->toBeFalse()
        ->and(Notification::query()->count())->toBe(0)
        ->and(DB::table('audits')->count())->toBe(0);
});
it('records a generic deferred timeline event and donor deferral source', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Defer Bank');
    $staff = T::staff($user, $bank);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);
    $attempt = app(RecordDonationStageAction::class)->handle(
        $attempt,
        DonationAction::Deferred,
        [
            'severity' => 'TEMPORARY',
            'outcome_notes' => 'Donor reported feeling unwell.',
            'interviewed_by' => ppl('Dr I'),
        ],
        $staff,
        baseVersion: $attempt->version,
    );

    $event = $attempt->timeline()->latest('id')->first();
    $freshDonor = $donor->fresh();

    expect($attempt->status)->toBe(DonationAttemptStatus::Deferred)
        ->and($event->action)->toBe(DonationAction::Deferred)
        ->and($event->details['severity'])->toBe('TEMPORARY')
        ->and($freshDonor->deferral_status)->toBe(DeferralSeverity::Temporary)
        ->and($freshDonor->deferral_source_attempt_id)->toBe($attempt->getKey())
        ->and($attempt->outcome_notes)->toBe('Donor reported feeling unwell.')
        ->and($attempt->version)->toBe(2);
});

it('changes a target only while waiting for phlebotomy and records details', function (): void {
    $profile = T::profile();
    $user = T::user($profile);
    $donor = T::donor($profile);
    $bank = T::facility('Changing Bank');
    $staff = T::staff($user, $bank);
    $request = T::request($bank, $staff);
    $slot = T::requestUnit($request);

    $attempt = app(StartDonationAttemptAction::class)->handle($donor, $bank, $staff);
    $attempt = walkToPhlebotomy($attempt, $staff);

    $attempt = app(ChangeDonationTargetAction::class)->handle(
        attempt: $attempt,
        action: DonationAction::ChangeToRequested,
        data: [
            'request_id' => $request->getKey(),
            'details' => 'Screening confirmed the requested type and Rh factor.',
        ],
        actor: $staff,
        baseVersion: $attempt->version,
    );

    expect($attempt->request_id)->toBe($request->getKey())
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($attempt->timeline()->latest('id')->first()->action)->toBe(DonationAction::ChangeToRequested)
        ->and($attempt->timeline()->latest('id')->first()->details)->toEqualCanonicalizing([
            'reason' => 'Screening confirmed the requested type and Rh factor.',
            'from' => ['type' => 'WALK_IN_CURRENT_FACILITY'],
            'to' => [
                'type' => 'REQUESTED',
                'request_id' => $request->getKey(),
            ],
        ]);
});
