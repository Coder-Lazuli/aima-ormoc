<?php

namespace App\Actions;

use App\Enums\BloodComponent;
use App\Enums\BloodUnitAction;
use App\Enums\BloodUnitStatus;
use App\Enums\BsfStatus;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodRequest;
use App\Models\BloodServiceFacility;
use App\Models\BloodUnit;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\BloodDrives\DriveWillingSweeper;
use App\Services\BloodUnits\BatchPlacement;
use App\Services\BloodUnits\IncomingReservationNotifier;
use App\Services\Donations\BloodRequestSlotMatcher;
use App\Services\Donations\DonationTargetService;
use App\Services\FacilityPersonnelDirectory;
use App\Support\DonationEventTime;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CompleteDonationAction
{
    public function __construct(
        private readonly DonationTargetService $targets,
        private readonly BloodRequestSlotMatcher $matcher,
        private readonly IncomingReservationNotifier $incomingReservations,
        private readonly BatchPlacement $placement,
        private readonly DriveWillingSweeper $sweeper,
        private readonly FacilityPersonnelDirectory $personnel,
    ) {}

    public function handle(
        DonationAttempt $attempt,
        array $data,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
        ?CarbonInterface $occurredAt = null,
    ): DonationAttempt {
        return DB::transaction(function () use ($attempt, $data, $actor, $baseVersion, $occurredAt): DonationAttempt {
            $attempt = DonationAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($attempt, $baseVersion);
            $this->authorize($attempt, $actor);

            if ($attempt->status !== DonationAttemptStatus::WaitingPhlebotomy) {
                throw ValidationException::withMessages([
                    'status' => 'The attempt is not ready for phlebotomy.',
                ]);
            }

            // The unit's type is the one the screening recorded: the form shows it locked and
            // sends nothing, so it is taken from the attempt.
            if (blank($data['blood_type'] ?? null) && blank($data['rh_factor'] ?? null)) {
                $data['blood_type'] = $attempt->blood_type;
                $data['rh_factor'] = $attempt->rh_factor;
            }

            // R4.1: how the blood is kept was said when the attempt began (the facility it is for asked), so it is
            // not chosen again here and the form's is ignored.
            if ($attempt->walkin_collection_path !== null) {
                $data['collection_path'] = $attempt->walkin_collection_path;
            }

            // R4.1: a blood request with slots for only one path decides it: whole blood when only whole-blood slots
            // are open, processing when only component slots are. The form's choice is ignored then; with slots for
            // both it stays staff's, and with none the collection is refused below.
            if ($attempt->request_id !== null && ($request = BloodRequest::query()->find($attempt->request_id)) !== null) {
                $options = $this->matcher->collectionOptions($request);

                if ($options->canQuarantine() xor $options->canProcess()) {
                    $data['collection_path'] = ($options->canQuarantine() ? BloodUnitStatus::Quarantined : BloodUnitStatus::Processing)->value;
                }
            }

            $validated = $this->validate($data, $attempt);

            // The person who collected, on the facility's roster (added to it if new).
            $collector = $this->personnel->resolve($attempt->blood_bank_id, $validated['collected_by'], $actor, 'collected_by');
            $validated['collected_by'] = $collector->name;
            $validated['collected_by_personnel_id'] = $collector->getKey();

            // When the blood was collected: now, or the time staff state. The one moment is
            // the unit's collection time, the attempt's end and the DONATED entry, so R6.3
            // reads the same date whichever it asks.
            $recordedAt = now();
            $at = DonationEventTime::resolve($attempt, $occurredAt, $recordedAt);
            $collectionStatus = BloodUnitStatus::from($validated['collection_path']);
            ['request' => $request, 'destination' => $destination] = $this->resolveCollectionTarget(
                $attempt,
                $collectionStatus,
            );

            $unit = $this->createCollectedUnit(
                $attempt,
                $validated,
                $collectionStatus,
                $request,
                $destination,
                $actor,
                $at,
            );

            // R4.2.1: the QUARANTINED path links an open WHOLE_BLOOD slot in
            // this same transaction, before the screening result is known.
            if ($request !== null && $collectionStatus === BloodUnitStatus::Quarantined) {
                $this->matcher->linkWholeBloodAtCollection(
                    $request,
                    $unit->refresh(),
                    $attempt->bloodBank,
                    $actor,
                );
            }

            $this->markAttemptDonated($attempt, $unit, $validated, $actor, $at, $recordedAt);
            $this->notifyDestination($unit, $attempt, $request);

            return $attempt->refresh();
        });
    }

    /**
     * @return array{request: BloodRequest|null, destination: BloodServiceFacility|null}
     */
    private function resolveCollectionTarget(
        DonationAttempt $attempt,
        BloodUnitStatus $collectionStatus,
    ): array {
        if ($attempt->request_id === null) {
            return [
                'request' => null,
                'destination' => $this->targets->lockWalkinDestination(
                    $attempt->walkin_intended_bsf_id,
                    $attempt->bloodBank,
                ),
            ];
        }

        $request = $this->targets->lockRequest($attempt->request_id, $attempt->bloodBank);
        $this->targets->assertCompatible($attempt, $request);

        // R4.2.1: the decision is shaped by what the request still needs. When
        // no open slot remains, staff must redirect before the unit is minted.
        $options = $this->matcher->collectionOptions($request);

        if (! $options->hasOpenSlots) {
            throw ValidationException::withMessages([
                'collection_path' => 'The linked blood request no longer has any open slots. Redirect this donation to a walk-in or another request.',
            ]);
        }

        if ($collectionStatus === BloodUnitStatus::Quarantined && ! $options->canQuarantine()) {
            throw ValidationException::withMessages([
                'collection_path' => 'A quarantine collection requires an open whole-blood slot on the linked request.',
            ]);
        }

        if ($collectionStatus === BloodUnitStatus::Processing && ! $options->canProcess()) {
            throw ValidationException::withMessages([
                'collection_path' => 'Processing this donation requires an open processed-component slot on the linked request.',
            ]);
        }

        return ['request' => $request, 'destination' => null];
    }

    private function createCollectedUnit(
        DonationAttempt $attempt,
        array $validated,
        BloodUnitStatus $collectionStatus,
        ?BloodRequest $request,
        ?BloodServiceFacility $destination,
        BsfStaffAccount $actor,
        Carbon $at,
    ): BloodUnit {
        $serialNumber = (string) Str::uuid();

        // R4.2.10: a bag kept whole and reserved for another facility's stock goes into a batch for it at once, still in
        // screening. A bag to be processed joins none: its components, which are the stock, join when they are made.
        $batch = $destination !== null && $collectionStatus === BloodUnitStatus::Quarantined
            ? $this->placement->forFacility(
                $attempt->bloodBank,
                $actor,
                (int) $destination->getKey(),
                sprintf('for %s when a donation was collected', $destination->full_name),
                $at,
            )
            : null;

        $unit = BloodUnit::create([
            'serial_number' => $serialNumber,
            'type' => $validated['blood_type'],
            'rh_factor' => $validated['rh_factor'],
            'component' => 'WHOLE_BLOOD',
            'anticoagulant' => $validated['anticoagulant'],
            'derivation_type' => null,
            'root_id' => $serialNumber,
            'parent_id' => null,
            // One volume: a freshly collected bag is as full as it can be.
            'max_approx_volume_ml' => $validated['volume_ml'],
            'current_approx_volume_ml' => $validated['volume_ml'],
            'min_temp_c' => $validated['min_temp_c'],
            'max_temp_c' => $validated['max_temp_c'],
            'donor_id' => $attempt->donor_id,
            'status' => $collectionStatus,
            'kept_by_verified_bsf' => $attempt->blood_bank_id,
            'source_bsf_id' => $attempt->bloodBank->bsf_id,
            'batch_id' => $batch?->getKey(),
            'request_id' => $request?->getKey(),
            'request_unit_id' => null,
            'collection' => $at,
            // Not typed: the collection time plus the anticoagulant's shelf life.
            'expiration' => $at->copy()->addDays(BloodComponent::WholeBlood->shelfLifeDays($validated['anticoagulant'])),
            'added_by' => $actor->getKey(),
            'added_at' => now(),
            'updated_by' => $actor->getKey(),
            'updated_at' => now(),
            'version' => 1,
        ]);

        $unit->timeline()->create([
            'action' => BloodUnitAction::Collected,
            'recorded_by' => $actor->getKey(),
            'bsf_verified_id_at_time' => $attempt->blood_bank_id,
            'description' => "Whole blood unit collected from donor for donation attempt {$attempt->getKey()}.",
            // What staff noted about the collection, if anything. It belongs to the unit's own record, not to
            // the attempt's outcome notes, which are the reason for a deferral or a cancellation.
            'notes' => filled($validated['collection_notes'] ?? null) ? trim($validated['collection_notes']) : null,
            'occured_at' => $at,
        ]);

        // R4.1: only a walk-in with a cross-facility intended destination is
        // auto-reserved at collection. A request-linked unit waits for matching.
        if ($batch !== null) {
            $unit->timeline()->create([
                'action' => BloodUnitAction::Reserved,
                'recorded_by' => $actor->getKey(),
                'bsf_verified_id_at_time' => $attempt->blood_bank_id,
                'description' => 'Collected unit reserved for its intended destination.',
                'occured_at' => $at,
                'batch_id' => $batch?->getKey(),
            ]);
        }

        return $unit;
    }

    private function markAttemptDonated(
        DonationAttempt $attempt,
        BloodUnit $unit,
        array $validated,
        BsfStaffAccount $actor,
        Carbon $at,
        Carbon $recordedAt,
    ): void {
        $attempt->update([
            'collected_blood_id' => $unit->getKey(),
            'collected_by' => $validated['collected_by'],
            'collected_by_personnel_id' => $validated['collected_by_personnel_id'],
            'status' => DonationAttemptStatus::Donated,
            'ended_at' => $at,
            'updated_at' => now(),
            'updated_by' => $actor->getKey(),
            'version' => $attempt->version + 1,
        ]);

        $details = DonationEventTime::details($attempt, $at, $recordedAt);

        $attempt->timeline()->create([
            'action' => DonationAction::Donated,
            'details' => $details === [] ? null : $details,
            'recorded_by' => $actor->getKey(),
            'occured_at' => $at,
        ]);

        // R5.3-EX15's DONATED trigger. The attempt's own `from_blood_drive_id`
        // is passed through so the sweep preserves the vote for the drive this
        // donation was made at: clearing it would erase a fulfilled one and drop
        // the host's live headcount at the moment the donation lands.
        //
        // Read after the timeline write, so the DONATED entry that just changed
        // this donor's eligibility is already there to be measured against.
        $this->sweeper->afterDonation(
            Donor::query()->whereKey($attempt->donor_id)->firstOrFail(),
            $attempt->from_blood_drive_id === null ? null : (int) $attempt->from_blood_drive_id,
        );
    }

    private function notifyDestination(
        BloodUnit $unit,
        DonationAttempt $attempt,
        ?BloodRequest $request,
    ): void {
        // R4.1: a donation for a request tells the requesting facility at collection. One for another facility's
        // stock tells nobody yet: that facility hears when the units are stored and reserved for it (R4.2.4).
        $destinationVerified = $request?->fromBsfVerified;

        if ($destinationVerified === null) {
            return;
        }

        $this->incomingReservations->notify(
            $unit,
            $destinationVerified,
            context: [
                'donation_attempt_id' => $attempt->getKey(),
                // R4.2.10: the batch the unit went into, when the request is another facility's, so the notice can open it.
                ...($unit->batch_id === null ? [] : ['blood_batch_id' => $unit->batch_id]),
            ],
        );
    }

    private function validate(array $data, DonationAttempt $attempt): array
    {
        $validator = Validator::make($data, [
            'collected_by' => ['required', 'max:255', 'regex:/\S/'],
            'blood_type' => ['required', 'in:A,B,AB,O'],
            'rh_factor' => ['required', 'in:POSITIVE,NEGATIVE'],
            'anticoagulant' => ['required', 'in:CPDA_1,CPD,ACD'],
            'collection_path' => ['required', 'in:PROCESSING,QUARANTINED'],
            'volume_ml' => ['required', 'integer', 'between:1,1000'],
            'min_temp_c' => ['required', 'integer'],
            'max_temp_c' => ['required', 'integer'],
            'collection_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $validator->after(function ($validator) use ($data): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // A collected unit is whole blood: its storage range may narrow, never leave, that component's.
            [$lowest, $highest] = BloodComponent::WholeBlood->storageRangeC();

            foreach (['min_temp_c' => 'minimum', 'max_temp_c' => 'maximum'] as $field => $word) {
                if ((int) $data[$field] < $lowest || (int) $data[$field] > $highest) {
                    $validator->errors()->add($field, "The {$word} temperature must be between {$lowest} and {$highest} °C.");
                }
            }

            if ((int) $data['min_temp_c'] > (int) $data['max_temp_c']) {
                $validator->errors()->add('min_temp_c', 'The minimum temperature cannot exceed the maximum temperature.');
            }
        });

        $validated = $validator->validate();

        if ($validated['blood_type'] !== $attempt->blood_type || $validated['rh_factor'] !== $attempt->rh_factor) {
            throw ValidationException::withMessages([
                'blood_type' => 'The collected unit must match the type and Rh factor recorded at initial screening.',
            ]);
        }

        return $validated;
    }

    private function assertVersion(DonationAttempt $attempt, ?int $baseVersion): void
    {
        if ($baseVersion !== null && (int) $baseVersion !== (int) $attempt->version) {
            throw ValidationException::withMessages([
                'version' => 'This record was modified by another user. Please refresh and try again.',
            ]);
        }
    }

    private function authorize(DonationAttempt $attempt, BsfStaffAccount $actor): void
    {
        $actor->loadMissing('bsfVerified');

        if (
            $actor->suspended
            || $actor->bsfVerified?->status !== BsfStatus::Active
            || ! $actor->canPerformBankOnlyActions()
            || (int) $attempt->blood_bank_id !== (int) $actor->bsf_verified_id
        ) {
            throw new AuthorizationException('Only active staff of the blood bank holding this attempt can complete it.');
        }
    }
}
