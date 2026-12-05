<?php

use App\Actions\AddUnitsToBatchAction;
use App\Actions\DispatchBatchAction;
use App\Actions\TransferBloodUnitAction;
use App\Enums\BloodBatchStatus;
use App\Enums\BloodDriveAction;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Enums\FacilityDecommissionStatus;
use App\Enums\RequestUnitStatus;
use App\Jobs\DecommissionFacilityJob;
use App\Models\Audit;
use App\Models\BloodDrive;
use App\Models\BloodDriveBsfPartner;
use App\Models\BloodUnit;
use App\Models\DonationAttempt;
use App\Models\FacilityDecommission;
use App\Models\User;
use App\Services\Donations\BloodRequestSlotMatcher;
use App\Services\Facilities\Decommission\CancelDrivesStep;
use App\Services\Facilities\Decommission\CancelOpenAttemptsStep;
use App\Services\Facilities\Decommission\CancelRequestsStep;
use App\Services\Facilities\Decommission\RetargetAttemptsStep;
use App\Services\Facilities\Decommission\SettleUnitsStep;
use App\Services\Facilities\FacilityDecommissioner;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BloodUnitFixtures as T;

/*
| R3.1: what a decommission does, step by step. Each step is checked on its own, and the whole run once, including that
| running it again finds nothing left to do.
*/

beforeEach(function (): void {
    T::seedReferenceData();
    Queue::fake([DecommissionFacilityJob::class]);

    $this->closing = T::facility('Closing Bank');
    $this->closingStaff = T::staff(T::user(T::profile('Closing', 'Staff')), $this->closing, 'ADMINISTRATOR');
    $this->other = T::facility('Other Bank');
    $this->otherStaff = T::staff(T::user(T::profile('Other', 'Staff')), $this->other, 'ADMINISTRATOR');

    $user = User::factory()->withAppAdmin()->create();
    $this->actingAs($user);
    $this->admin = $user->appAdminAccount;

    $this->run = FacilityDecommission::query()->create([
        'bsf_verified_id' => $this->closing->getKey(),
        'started_by' => $this->admin->getKey(),
        'status' => FacilityDecommissionStatus::Running,
    ]);
});

function decommissionAttempt(object $bank, object $staff, DonationAttemptStatus $status, array $overrides = []): DonationAttempt
{
    return DonationAttempt::factory()->create([
        'blood_bank_id' => $bank->getKey(),
        'donor_id' => T::donor(T::profile('Donor'.fake()->unique()->numberBetween(1, 99999)))->id,
        'status' => $status,
        'created_by' => $staff->getKey(),
        'updated_by' => $staff->getKey(),
        ...$overrides,
    ]);
}

it('cancels the bank\'s open attempts by the facility, and leaves ended ones (R3.1)', function (): void {
    $open = decommissionAttempt($this->closing, $this->closingStaff, DonationAttemptStatus::WaitingExamination);
    $done = decommissionAttempt($this->closing, $this->closingStaff, DonationAttemptStatus::Donated, ['ended_at' => now()]);
    $elsewhere = decommissionAttempt($this->other, $this->otherStaff, DonationAttemptStatus::WaitingInterview);

    $counts = app(CancelOpenAttemptsStep::class)->settle($this->closing, $this->run);

    expect($counts)->toBe(['attempts_cancelled' => 1])
        ->and($open->fresh()->status)->toBe(DonationAttemptStatus::BloodBankCancelled)
        ->and($open->fresh()->outcome_notes)->toBe('The blood bank was decommissioned.')
        ->and($open->fresh()->ended_at)->not->toBeNull()
        ->and($done->fresh()->status)->toBe(DonationAttemptStatus::Donated)
        ->and($elsewhere->fresh()->status)->toBe(DonationAttemptStatus::WaitingInterview);

    $entry = $open->timeline()->where('action', DonationAction::BloodBankCancelled)->sole();

    expect($entry->recorded_by)->toBeNull();

    // Nothing left: a second run does nothing.
    expect(app(CancelOpenAttemptsStep::class)->settle($this->closing, $this->run))->toBe(['attempts_cancelled' => 0]);
});

it('changes other banks\' attempts for its requests or its stock to their own inventory, and says why (R3.1)', function (): void {
    $request = T::request($this->closing, $this->closingStaff, published: true);
    $forRequest = decommissionAttempt($this->other, $this->otherStaff, DonationAttemptStatus::WaitingCheckup, ['request_id' => $request->getKey()]);
    $forStock = decommissionAttempt($this->other, $this->otherStaff, DonationAttemptStatus::WaitingInterview, ['walkin_intended_bsf_id' => $this->closing->bsf_id, 'walkin_collection_path' => 'PROCESSING']);
    $unrelated = decommissionAttempt($this->other, $this->otherStaff, DonationAttemptStatus::WaitingInterview);

    $counts = app(RetargetAttemptsStep::class)->settle($this->closing, $this->run);

    expect($counts)->toBe(['attempts_retargeted' => 2])
        ->and($forRequest->fresh()->request_id)->toBeNull()
        ->and($forStock->fresh()->walkin_intended_bsf_id)->toBeNull()
        ->and($forStock->fresh()->walkin_collection_path)->toBeNull()
        ->and($unrelated->fresh()->status)->toBe(DonationAttemptStatus::WaitingInterview);

    $entry = $forRequest->timeline()->where('action', DonationAction::ChangeToWalkIn)->sole();

    expect($entry->details['from'])->toBe(['type' => 'REQUESTED', 'request_id' => $request->getKey()])
        ->and($entry->details['to'])->toBe(['type' => 'WALK_IN_CURRENT_FACILITY'])
        ->and($entry->details['reason'])->toContain('decommissioned')
        ->and($entry->recorded_by)->toBeNull();
});

it('cancels the facility\'s open requests and gives back the units linked to them (R3.1)', function (): void {
    $request = T::request($this->closing, $this->closingStaff, published: true);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $second = T::requestUnit($request, 'WHOLE_BLOOD');
    $supplied = T::screenedUnit($this->other, $this->otherStaff, BloodUnitStatus::Stored);
    app(BloodRequestSlotMatcher::class)->earmarkStoredUnit($slot, $supplied, $this->other, $this->otherStaff);

    expect($supplied->fresh()->destination_bsf_id)->toBe($this->closing->bsf_id);

    $counts = app(CancelRequestsStep::class)->settle($this->closing, $this->run);

    expect($counts)->toBe(['requests_settled' => 1, 'slots_cancelled' => 2])
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($second->fresh()->status)->toBe(RequestUnitStatus::Cancelled)
        ->and($request->fresh()->status)->toBe(BloodRequestStatus::Cancelled)
        ->and($supplied->fresh()->request_unit_id)->toBeNull()
        ->and($supplied->fresh()->destination_bsf_id)->toBeNull()
        ->and($supplied->fresh()->status)->toBe(BloodUnitStatus::Stored);
});

it('settles the units: discards, transfers out (those on their way from it too), clears reservations, returns and leaves the rest (R3.1)', function (): void {
    $processing = T::unit($this->closing, $this->closingStaff, BloodUnitStatus::Processing);
    $quarantined = T::unit($this->closing, $this->closingStaff, BloodUnitStatus::Quarantined);
    $stored = T::screenedUnit($this->closing, $this->closingStaff, BloodUnitStatus::Stored);
    $reserved = T::screenedUnit($this->closing, $this->closingStaff, BloodUnitStatus::Stored, ['destination_bsf_id' => $this->other->bsf_id]);
    $toDiscard = T::unit($this->closing, $this->closingStaff, BloodUnitStatus::ToDiscard);
    $issued = T::unit($this->closing, $this->closingStaff, BloodUnitStatus::Issued);
    $leaving = T::screenedUnit($this->closing, $this->closingStaff, BloodUnitStatus::InTransit, ['destination_bsf_id' => $this->other->bsf_id]);

    $setAsideForIt = T::screenedUnit($this->other, $this->otherStaff, BloodUnitStatus::Stored, ['destination_bsf_id' => $this->closing->bsf_id]);
    $comingToIt = T::screenedUnit($this->other, $this->otherStaff, BloodUnitStatus::InTransit, ['destination_bsf_id' => $this->closing->bsf_id]);

    $counts = app(SettleUnitsStep::class)->settle($this->closing, $this->run);

    expect($counts)->toBe(['discarded' => 1, 'transferred_out' => 4, 'reservations_cleared' => 2, 'returned_to_sender' => 1])
        ->and($processing->fresh()->status)->toBe(BloodUnitStatus::Discarded)
        ->and($quarantined->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem)
        ->and($stored->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem)
        ->and($reserved->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem)
        ->and($reserved->fresh()->destination_bsf_id)->toBeNull()
        ->and($toDiscard->fresh()->status)->toBe(BloodUnitStatus::ToDiscard)
        ->and($issued->fresh()->status)->toBe(BloodUnitStatus::Issued)
        ->and($leaving->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem)
        ->and($leaving->fresh()->destination_bsf_id)->toBeNull()
        ->and($setAsideForIt->fresh()->destination_bsf_id)->toBeNull()
        ->and($setAsideForIt->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($comingToIt->fresh()->status)->toBe(BloodUnitStatus::Stored)
        ->and($comingToIt->fresh()->destination_bsf_id)->toBeNull()
        ->and($comingToIt->fresh()->kept_by_verified_bsf)->toBe($this->other->getKey());

    // Every one of them says so in its own history, with no staff member behind it.
    expect($stored->timeline()->latest('id')->first()->recorded_by)->toBeNull()
        ->and($stored->timeline()->latest('id')->first()->description)->toContain('decommissioned');
});

it('transfers out a unit on its way from it to another facility\'s request, reopens the slot and tells that facility (R3.1)', function (): void {
    $request = T::request($this->other, $this->otherStaff, published: true);
    $slot = T::requestUnit($request, 'WHOLE_BLOOD');
    $unit = T::screenedUnit($this->closing, $this->closingStaff, BloodUnitStatus::Stored);
    app(BloodRequestSlotMatcher::class)->earmarkStoredUnit($slot, $unit, $this->closing, $this->closingStaff);
    app(TransferBloodUnitAction::class)->dispatch($unit->fresh(), $this->closingStaff);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::InTransit)
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::InTransit);

    app(SettleUnitsStep::class)->settle($this->closing, $this->run);

    expect($unit->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem)
        ->and($unit->fresh()->request_unit_id)->toBeNull()
        ->and($slot->fresh()->status)->toBe(RequestUnitStatus::Pending);
});
it('sends a unit on its way to a decommissioned facility out of the system when its sender is decommissioned too (R3.1)', function (): void {
    $this->other->update(['status' => BsfStatus::Decommissioned]);
    $coming = T::screenedUnit($this->other, $this->otherStaff, BloodUnitStatus::InTransit, ['destination_bsf_id' => $this->closing->bsf_id]);

    app(SettleUnitsStep::class)->settle($this->closing, $this->run);

    expect($coming->fresh()->status)->toBe(BloodUnitStatus::TransferredOutOfSystem);
});

it('takes the units of the closing facility\'s batches out of them: an open batch is cancelled, one a courier has is closed (R3.1, R4.2.10)', function (): void {
    $stored = T::screenedUnit($this->closing, $this->closingStaff, BloodUnitStatus::Stored);
    $screening = T::unit($this->closing, $this->closingStaff, BloodUnitStatus::Quarantined);
    $going = T::screenedUnit($this->closing, $this->closingStaff, BloodUnitStatus::Stored);

    $open = app(AddUnitsToBatchAction::class)->handle($this->closingStaff, $this->other->bsf_id, [$stored->getKey(), $screening->getKey()])['batch'];
    $courier = app(AddUnitsToBatchAction::class)->handle($this->closingStaff, $this->other->bsf_id, [$going->getKey()])['batch'];
    $courier = app(DispatchBatchAction::class)->handle($courier, $this->closingStaff);

    expect($courier->status)->toBe(BloodBatchStatus::InTransit);

    app(SettleUnitsStep::class)->settle($this->closing, $this->run);

    expect($open->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($courier->fresh()->status)->toBe(BloodBatchStatus::Closed)
        ->and(collect([$stored, $screening, $going])->map(fn ($unit): array => [$unit->fresh()->batch_id, $unit->fresh()->status])->all())
        ->each->toBe([null, BloodUnitStatus::TransferredOutOfSystem])
        // The stored unit's reservation ended first, naming the batch; the one still in screening was transferred out of it.
        ->and($stored->timeline()->where('action', BloodUnitAction::ReservationCleared)->first()->batch_id)->toBe($open->getKey())
        ->and($screening->timeline()->where('action', BloodUnitAction::Transferred)->latest('id')->first()->batch_id)->toBe($open->getKey());
});

it('takes the units set aside for the closing facility out of their batches: an open batch is cancelled, one in transit returns to its sender and closes (R3.1, R4.2.10)', function (): void {
    $stored = T::screenedUnit($this->other, $this->otherStaff, BloodUnitStatus::Stored);
    $screening = T::unit($this->other, $this->otherStaff, BloodUnitStatus::Quarantined);
    $going = T::screenedUnit($this->other, $this->otherStaff, BloodUnitStatus::Stored);

    $open = app(AddUnitsToBatchAction::class)->handle($this->otherStaff, $this->closing->bsf_id, [$stored->getKey(), $screening->getKey()])['batch'];
    $courier = app(AddUnitsToBatchAction::class)->handle($this->otherStaff, $this->closing->bsf_id, [$going->getKey()])['batch'];
    app(DispatchBatchAction::class)->handle($courier, $this->otherStaff);

    app(SettleUnitsStep::class)->settle($this->closing, $this->run);

    expect($open->fresh()->status)->toBe(BloodBatchStatus::Cancelled)
        ->and($courier->fresh()->status)->toBe(BloodBatchStatus::Closed)
        ->and($stored->fresh())->batch_id->toBeNull()->destination_bsf_id->toBeNull()->status->toBe(BloodUnitStatus::Stored)
        ->and($screening->fresh())->batch_id->toBeNull()->destination_bsf_id->toBeNull()->status->toBe(BloodUnitStatus::Quarantined)
        ->and($going->fresh())->batch_id->toBeNull()->destination_bsf_id->toBeNull()->status->toBe(BloodUnitStatus::Stored)
        ->and($going->fresh()->kept_by_verified_bsf)->toBe($this->other->getKey())
        ->and($stored->timeline()->where('action', BloodUnitAction::ReservationCleared)->first()->batch_id)->toBe($open->getKey());
});

it('cancels the drives it hosts that have not started, and takes it off other drives as a partner (R3.1)', function (): void {
    $upcoming = BloodDrive::factory()->hostedBy($this->closing)->create(['created_by' => $this->closingStaff->getKey()]);
    $ongoing = BloodDrive::factory()->hostedBy($this->closing)->create(['created_by' => $this->closingStaff->getKey(), 'start' => now()->subHour(), 'end' => now()->addHours(5)]);
    $theirs = BloodDrive::factory()->hostedBy($this->other)->create(['created_by' => $this->otherStaff->getKey()]);
    $accepted = BloodDriveBsfPartner::query()->create(['blood_drive_id' => $theirs->getKey(), 'partner_bsf_id' => $this->closing->getKey(), 'invited_at' => now(), 'accepted_at' => now()]);
    $otherUpcoming = BloodDrive::factory()->hostedBy($this->other)->create(['created_by' => $this->otherStaff->getKey()]);
    BloodDriveBsfPartner::query()->create(['blood_drive_id' => $otherUpcoming->getKey(), 'partner_bsf_id' => $this->closing->getKey(), 'invited_at' => now(), 'accepted_at' => null]);

    $counts = app(CancelDrivesStep::class)->settle($this->closing, $this->run);

    expect($counts)->toBe(['drives_cancelled' => 1, 'partnerships_removed' => 2])
        ->and($upcoming->fresh()->isCancelled())->toBeTrue()
        ->and($upcoming->fresh()->cancelled_by)->toBeNull()
        ->and($ongoing->fresh()->isCancelled())->toBeFalse()
        ->and($theirs->fresh()->isCancelled())->toBeFalse()
        ->and(BloodDriveBsfPartner::query()->where('partner_bsf_id', $this->closing->getKey())->count())->toBe(0);

    $cancelled = $upcoming->timeline()->where('action', BloodDriveAction::Cancelled)->sole();
    $withdrawn = $theirs->timeline()->where('action', BloodDriveAction::InvitedBsfWithdrawn)->sole();
    $declined = $otherUpcoming->timeline()->where('action', BloodDriveAction::InvitedBsfDeclined)->sole();

    expect($cancelled->recorded_by)->toBeNull()
        ->and($withdrawn->recorded_by)->toBeNull()
        ->and($withdrawn->partner_bsf_id)->toBe($this->closing->getKey())
        ->and($declined->recorded_by)->toBeNull();
});
it('runs every step for a decommission, completes the run and finds nothing left the second time (R3.1)', function (): void {
    decommissionAttempt($this->closing, $this->closingStaff, DonationAttemptStatus::WaitingInterview);
    T::request($this->closing, $this->closingStaff);
    T::screenedUnit($this->closing, $this->closingStaff, BloodUnitStatus::Stored);

    app(FacilityDecommissioner::class)->run($this->run);

    $run = $this->run->fresh();

    expect($run->status)->toBe(FacilityDecommissionStatus::Completed)
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->totals['attempts']['attempts_cancelled'])->toBe(1)
        ->and($run->totals['requests']['slots_cancelled'])->toBe(0)
        ->and($run->totals['units']['transferred_out'])->toBe(1)
        ->and(BloodUnit::query()->where('status', BloodUnitStatus::Stored->value)->count())->toBe(0);

    $audit = Audit::query()->whereHas('action', fn ($query) => $query->where('code', 'FACILITY_DECOMMISSION_FINISHED'))->sole();

    expect($audit->subject_id)->toBe($this->closing->bsf_id)
        ->and($audit->actor_id)->toBeNull()
        ->and($audit->details['totals']['units']['transferred_out'])->toBe(1);

    $again = FacilityDecommission::query()->create(['bsf_verified_id' => $this->closing->getKey(), 'started_by' => $this->admin->getKey()]);
    app(FacilityDecommissioner::class)->run($again);

    expect($again->fresh()->totals['attempts']['attempts_cancelled'])->toBe(0)
        ->and($again->fresh()->totals['units']['transferred_out'])->toBe(0);
});
