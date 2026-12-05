<?php

use App\Actions\DiscardBloodUnitAction;
use App\Actions\ProcessComponentAction;
use App\Actions\RecordDonationStageAction;
use App\Actions\RecordScreeningResultAction;
use App\Actions\StartDonationAttemptAction;
use App\Enums\BloodBatchAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodBatchTarget;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\DonationAction;
use App\Enums\RequestUnitStatus;
use App\Models\BloodBatch;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\DonationAttempt;
use App\Models\Notification;
use App\Services\BloodUnits\BloodUnitExpiry;
use Tests\Support\BloodUnitFixtures;
use Tests\Support\DonationAttemptTestSupport as T;

/*
| R4.2.10, B149 (slice 4a) — what the system sets aside by itself goes into a batch: a donation kept whole for another
| facility's stock or request, at collection; what a reserved or linked bag yields, at processing. The sender's newest open
| batch for the same target is used, else a new one; a batch a courier has is never joined; the sender's own request needs none.
*/

function autoWalk(DonationAttempt $attempt, $staff): DonationAttempt
{
    foreach ([
        [DonationAction::PassedInterview, ['interviewed_by' => ppl('Interviewer')]],
        [DonationAction::PassedPhysicalExamination, ['examined_by' => ppl('Examiner'), 'blood_pressure_mmhg' => '120/80', 'temperature_c' => '36.5', 'pulse_rate_bpm' => 72, 'weight_kg' => 60.5]],
        [DonationAction::PassedCheckup, ['checked_up_by' => ppl('Checkup')]],
        [DonationAction::PassedInitialScreening, ['screened_by' => ppl('Screening'), 'blood_type' => 'O', 'rh_factor' => 'POSITIVE', 'hemoglobin' => '14.5']],
    ] as [$action, $data]) {
        $attempt = app(RecordDonationStageAction::class)->handle($attempt, $action, $data, $staff, baseVersion: $attempt->version);
    }

    return $attempt;
}

function autoDonate(DonationAttempt $attempt, $staff, string $path): DonationAttempt
{
    return app(RecordDonationStageAction::class)->handle($attempt, DonationAction::Donated, [
        'collected_by' => ppl('Phlebotomist'),
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'anticoagulant' => 'CPDA_1',
        'collection_path' => $path,
        'volume_ml' => 450,
        'min_temp_c' => 1,
        'max_temp_c' => 6,
        'expiration' => now()->addDays(35)->format('Y-m-d H:i'),
    ], $staff, baseVersion: $attempt->version);
}

/** A donor, walked to phlebotomy at the collecting bank toward one target. */
function autoAttempt(object $test, array $target, string $name = 'Donor'): DonationAttempt
{
    $attempt = app(StartDonationAttemptAction::class)->handle(...[
        'donor' => T::donor(T::profile($name)),
        'bloodBank' => $test->bank,
        'actor' => $test->staff,
        ...$target,
    ]);

    return autoWalk($attempt, $test->staff);
}

function autoUnit(DonationAttempt $attempt): BloodUnit
{
    return BloodUnit::query()->whereKey($attempt->collected_blood_id)->firstOrFail();
}

function autoComponents(object $test, BloodUnit $root, array $components = ['PACKED_RBC', 'PLATELETS']): array
{
    $rows = [
        'PACKED_RBC' => ['component' => 'PACKED_RBC', 'additive_solution' => 'NONE', 'volume_ml' => 250, 'min_temp_c' => 2, 'max_temp_c' => 6],
        'PLATELETS' => ['component' => 'PLATELETS', 'volume_ml' => 50, 'min_temp_c' => 20, 'max_temp_c' => 24],
        'FRESH_FROZEN_PLASMA' => ['component' => 'FRESH_FROZEN_PLASMA', 'volume_ml' => 200, 'min_temp_c' => -30, 'max_temp_c' => -18],
    ];

    return app(ProcessComponentAction::class)->handle($root, ['components' => array_map(fn (string $name): array => $rows[$name], $components)], $test->staff)->all();
}

beforeEach(function (): void {
    BloodUnitFixtures::seedReferenceData();

    $this->bank = T::facility('Collecting Bank');
    $this->staff = T::staff(T::user(T::profile('Collector')), $this->bank, 'ADMINISTRATOR');
    $this->peer = T::facility('Destination Bank');
    T::staff(T::user(T::profile('Receiver')), $this->peer, 'ADMINISTRATOR');
});

it('puts a donation kept whole for another facility\'s stock into a batch for it at collection, still in screening (R4.2.10)', function (): void {
    $attempt = autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id]), $this->staff, 'QUARANTINED');
    $unit = autoUnit($attempt);
    $batch = BloodBatch::query()->sole();

    expect($batch)
        ->status->toBe(BloodBatchStatus::Open)
        ->target_kind->toBe(BloodBatchTarget::Facility)
        ->destination_bsf_id->toBe($this->peer->bsf_id)
        ->request_id->toBeNull()
        ->from_verified_bsf_id->toBe($this->bank->getKey())
        ->and($batch->stateLabel())->toBe('Waiting for screening')
        ->and($unit->batch_id)->toBe($batch->getKey())
        ->and($unit->timeline()->where('action', BloodUnitAction::Reserved)->first()->batch_id)->toBe($batch->getKey())
        ->and($batch->timeline()->pluck('action')->all())->toBe([BloodBatchAction::Created])
        ->and(Notification::query()->count())->toBe(0);
});

it('tells the facility once when the unit is stored, naming the batch (R4.1, R4.2.4, R4.2.10)', function (): void {
    $attempt = autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id]), $this->staff, 'QUARANTINED');
    $unit = autoUnit($attempt);

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'PASSED'], $this->staff);

    expect(Notification::query()->count())->toBe(1)
        ->and(Notification::query()->first()->notification['blood_batch_id'])->toBe($unit->fresh()->batch_id)
        ->and(BloodBatch::query()->sole()->stateLabel())->toBe('Ready for pickup');
});

it('puts a second donation into the same open batch, and never into one a courier has (R4.2.10)', function (): void {
    autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id], 'First'), $this->staff, 'QUARANTINED');
    autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id], 'Second'), $this->staff, 'QUARANTINED');

    $batch = BloodBatch::query()->sole();

    expect($batch->units()->count())->toBe(2);

    $batch->update(['status' => BloodBatchStatus::InTransit->value]);

    autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id], 'Third'), $this->staff, 'QUARANTINED');

    expect(BloodBatch::query()->count())->toBe(2)
        ->and($batch->fresh()->units()->count())->toBe(2)
        ->and(BloodBatch::query()->open()->sole()->units()->count())->toBe(1);
});

it('keeps a bag to be processed out of any batch and puts what it yields into one batch (R4.2.2, R4.2.10)', function (): void {
    $attempt = autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id]), $this->staff, 'PROCESSING');
    $root = autoUnit($attempt);

    expect($root->batch_id)->toBeNull()->and(BloodBatch::query()->count())->toBe(0);

    $children = autoComponents($this, $root);
    $batch = BloodBatch::query()->sole();

    expect($batch->units()->count())->toBe(2)
        ->and(collect($children)->pluck('batch_id')->unique()->all())->toBe([$batch->getKey()])
        ->and($root->fresh()->batch_id)->toBeNull()
        ->and($root->fresh()->destination_bsf_id)->toBeNull()
        ->and($batch->destination_bsf_id)->toBe($this->peer->bsf_id)
        ->and(collect($children)->every(fn (BloodUnit $unit): bool => $unit->timeline()->where('action', BloodUnitAction::Reserved)->first()->batch_id === $batch->getKey()))->toBeTrue();
});

it('batches a donation for an unverified facility\'s stock too, which leaves the system at the handoff (R4.1, R4.2.10)', function (): void {
    $outside = BloodUnitFixtures::unverifiedFacility();

    autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $outside->bsf_id]), $this->staff, 'QUARANTINED');

    expect(BloodBatch::query()->sole())->destination_bsf_id->toBe($outside->bsf_id)->target_kind->toBe(BloodBatchTarget::Facility);
});

it('puts a donation linked to another facility\'s request into a batch for that request, and its own into none (R4.2.10, R5.2)', function (): void {
    $requester = $this->peer;
    $requesterStaff = T::staff(T::user(T::profile('Requester')), $requester, 'ADMINISTRATOR');
    $request = T::request($requester, $requesterStaff, published: true);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');

    $attempt = autoDonate(autoAttempt($this, ['requestId' => $request->getKey()]), $this->staff, 'QUARANTINED');
    $unit = autoUnit($attempt);
    $batch = BloodBatch::query()->sole();

    expect($batch)
        ->target_kind->toBe(BloodBatchTarget::Request)
        ->request_id->toBe($request->getKey())
        ->destination_bsf_id->toBe($requester->bsf_id)
        ->and($unit->fresh())
        ->batch_id->toBe($batch->getKey())
        ->request_unit_id->toBe($slot->getKey())
        ->and($unit->timeline()->where('action', BloodUnitAction::Reserved)->latest('occured_at')->first()->batch_id)->toBe($batch->getKey())
        ->and(Notification::query()->first()->notification['blood_batch_id'])->toBe($batch->getKey());

    // The collecting bank's own request: the unit is already where it is needed.
    $own = T::request($this->bank, $this->staff);
    T::requestUnit($own, 'WHOLE_BLOOD');

    $ownAttempt = autoDonate(autoAttempt($this, ['requestId' => $own->getKey()], 'Local'), $this->staff, 'QUARANTINED');

    expect(autoUnit($ownAttempt)->batch_id)->toBeNull()->and(BloodBatch::query()->count())->toBe(1);
});

it('puts the components a bag yields for another facility\'s request into one batch for it (R4.2.2, R4.2.10)', function (): void {
    $requesterStaff = T::staff(T::user(T::profile('Requester')), $this->peer, 'ADMINISTRATOR');
    $request = T::request($this->peer, $requesterStaff, published: true);
    T::requestUnit($request, 'PACKED_RBC');
    T::requestUnit($request, 'PLATELETS');

    $attempt = autoDonate(autoAttempt($this, ['requestId' => $request->getKey()]), $this->staff, 'PROCESSING');
    $root = autoUnit($attempt);

    expect(BloodBatch::query()->count())->toBe(0);

    $children = autoComponents($this, $root);
    $batch = BloodBatch::query()->sole();

    expect($batch->request_id)->toBe($request->getKey())
        ->and($batch->units()->count())->toBe(2)
        ->and(collect($children)->every(fn (BloodUnit $unit): bool => $unit->fresh()->request_unit_id !== null && $unit->fresh()->batch_id === $batch->getKey()))->toBeTrue();
});

it('puts the unit of a donation for a paper request into a batch for the request, and tells nobody (R5.2, R4.2.10)', function (): void {
    $outside = BloodUnitFixtures::unverifiedFacility();

    $attempt = autoDonate(autoAttempt($this, ['unverifiedRequest' => [
        'from_unverified_bsf_id' => $outside->getKey(),
        'physician' => 'Dr. Lorna Reyes',
        'patient_name' => 'Maria Santos',
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'is_emergency' => false,
        'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
    ]]), $this->staff, 'QUARANTINED');

    $request = BloodRequest::query()->sole();
    $batch = BloodBatch::query()->sole();

    expect($batch)
        ->target_kind->toBe(BloodBatchTarget::Request)
        ->request_id->toBe($request->getKey())
        ->destination_bsf_id->toBe($outside->bsf_id)
        ->and(autoUnit($attempt)->batch_id)->toBe($batch->getKey())
        ->and(Notification::query()->count())->toBe(0);
});

it('puts the components of a paper request\'s bag into one batch (R5.2, R4.2.10)', function (): void {
    $outside = BloodUnitFixtures::unverifiedFacility();

    $attempt = autoDonate(autoAttempt($this, ['unverifiedRequest' => [
        'from_unverified_bsf_id' => $outside->getKey(),
        'physician' => 'Dr. Lorna Reyes',
        'patient_name' => 'Maria Santos',
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'is_emergency' => false,
        'slots' => [['component' => 'PACKED_RBC', 'quantity' => 1], ['component' => 'PLATELETS', 'quantity' => 1]],
    ]]), $this->staff, 'PROCESSING');

    $children = autoComponents($this, autoUnit($attempt));
    $batch = BloodBatch::query()->sole();

    expect($batch->units()->count())->toBe(2)
        ->and($batch->destination_bsf_id)->toBe($outside->bsf_id)
        ->and(collect($children)->pluck('batch_id')->unique()->all())->toBe([$batch->getKey()]);
});

/*
| Slice 4b — a unit leaves its batch when it is no longer usable: it expires, fails its screening, or (for a paper request) loses its
| slot. The batch ends when none is left.
*/

it('takes a unit out of its batch when it expires, ending the batch when it was the last (R4.2.8, R4.2.10)', function (): void {
    $first = autoUnit(autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id], 'First'), $this->staff, 'QUARANTINED'));
    $second = autoUnit(autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id], 'Second'), $this->staff, 'QUARANTINED'));
    $batch = BloodBatch::query()->sole();

    $first->update(['expiration' => now()->subHour()]);
    app(BloodUnitExpiry::class)->settle($first);

    expect($first->fresh())->batch_id->toBeNull()->destination_bsf_id->toBeNull()
        ->and($first->timeline()->where('action', BloodUnitAction::Expired)->first()->batch_id)->toBe($batch->getKey())
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Open)
        ->and($batch->units()->count())->toBe(1);

    $second->update(['expiration' => now()->subHour()]);
    app(BloodUnitExpiry::class)->settle($second);

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($batch->timeline()->pluck('action')->last())->toBe(BloodBatchAction::Cancelled);
});

it('takes a unit out of its batch when its donation fails screening, tells the facility nothing and ends the batch (R4.2.4, R4.2.10)', function (): void {
    $root = autoUnit(autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id]), $this->staff, 'PROCESSING'));
    $children = autoComponents($this, $root);
    $batch = BloodBatch::query()->sole();

    app(RecordScreeningResultAction::class)->handle($root->fresh(), ['result' => 'FAILED', 'reactive' => ['hbsag']], $this->staff);

    foreach ($children as $child) {
        expect($child->fresh())->batch_id->toBeNull()->destination_bsf_id->toBeNull()
            ->and($child->timeline()->where('action', BloodUnitAction::FailedScreening)->first()->batch_id)->toBe($batch->getKey());
    }

    expect($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and(Notification::query()->count())->toBe(0);
});

it('takes a unit out of a request batch when its donation fails screening, reopening the slot (R4.2.1, R4.2.10)', function (): void {
    $requesterStaff = T::staff(T::user(T::profile('Requester')), $this->peer, 'ADMINISTRATOR');
    $request = T::request($this->peer, $requesterStaff, published: true);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');

    $unit = autoUnit(autoDonate(autoAttempt($this, ['requestId' => $request->getKey()]), $this->staff, 'QUARANTINED'));
    $batch = BloodBatch::query()->sole();

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED', 'reactive' => ['hbsag']], $this->staff);

    expect($unit->fresh())->batch_id->toBeNull()->destination_bsf_id->toBeNull()->request_unit_id->toBeNull()
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending)
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled);
});

it('takes a paper request\'s unit out of its batch when its donation fails screening (R5.2, R4.2.10)', function (): void {
    $outside = BloodUnitFixtures::unverifiedFacility();

    $attempt = autoDonate(autoAttempt($this, ['unverifiedRequest' => [
        'from_unverified_bsf_id' => $outside->getKey(),
        'physician' => 'Dr. Lorna Reyes',
        'patient_name' => 'Maria Santos',
        'blood_type' => 'O',
        'rh_factor' => 'POSITIVE',
        'is_emergency' => false,
        'slots' => [['component' => 'WHOLE_BLOOD', 'quantity' => 1]],
    ]]), $this->staff, 'QUARANTINED');
    $unit = autoUnit($attempt);
    $batch = BloodBatch::query()->sole();

    app(RecordScreeningResultAction::class)->handle($unit, ['result' => 'FAILED', 'reactive' => ['hbsag']], $this->staff);

    expect($unit->fresh())->batch_id->toBeNull()->destination_bsf_id->toBeNull()
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and(Notification::query()->count())->toBe(0);
});

it('takes a unit still in a batch out of it when its disposal is confirmed (R4.2.8, R4.2.10)', function (): void {
    $unit = autoUnit(autoDonate(autoAttempt($this, ['walkinIntendedBsfId' => $this->peer->bsf_id]), $this->staff, 'QUARANTINED'));
    $batch = BloodBatch::query()->sole();

    // Held for discard while still carrying its batch (a state the other paths now prevent, kept safe here too).
    $unit->update(['status' => BloodUnitStatus::ToDiscard->value]);

    app(DiscardBloodUnitAction::class)->handle($unit->fresh(), $this->staff);

    expect($unit->fresh())->batch_id->toBeNull()->destination_bsf_id->toBeNull()
        ->and($batch->fresh()->status)->toBe(BloodBatchStatus::Cancelled);
});
