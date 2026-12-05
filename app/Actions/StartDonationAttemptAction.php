<?php

namespace App\Actions;

use App\Enums\BsfStatus;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BloodRequest;
use App\Models\BsfStaffAccount;
use App\Models\BsfVerified;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\BloodDriveLinkGuard;
use App\Services\Donations\DonationTargetService;
use App\Support\DonorAge;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StartDonationAttemptAction
{
    public function __construct(
        private readonly DonationTargetService $targets,
        private readonly CreateBloodRequestAction $createRequest,
        private readonly BloodDriveLinkGuard $driveLinks,
    ) {}

    public function handle(
        Donor $donor,
        BsfVerified $bloodBank,
        BsfStaffAccount $actor,
        ?int $fromBloodDriveId = null,
        ?string $requestId = null,
        ?int $walkinIntendedBsfId = null,
        ?array $unverifiedRequest = null,
        ?Carbon $startedAt = null,
        ?string $walkinCollectionPath = null,
        ?string $walkinBloodGroup = null,
        bool $parentalConsent = false,
    ): DonationAttempt {
        return DB::transaction(function () use ($donor, $bloodBank, $actor, $fromBloodDriveId, $requestId, $walkinIntendedBsfId, $unverifiedRequest, $startedAt, $walkinCollectionPath, $walkinBloodGroup, $parentalConsent): DonationAttempt {
            $this->authorize($bloodBank, $actor);

            $donor = Donor::query()
                ->whereKey($donor->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertDonorCanStartAttempt($donor);

            $this->assertSingleTarget($requestId, $walkinIntendedBsfId, $unverifiedRequest);
            [$walkinBloodType, $walkinRhFactor] = $this->targets->walkinWishes($walkinIntendedBsfId, $walkinCollectionPath, $walkinBloodGroup);

            // R4.1/R5.2: a donor walking in to donate toward an unverified
            // facility's physical paper request has the request and its slots
            // created in this same intake transaction, shaped to match the
            // paper. The attempt is then bound to it exactly as it would be to
            // any other request - R4.1's "bound to the request as a whole"
            // rule is unchanged by who the request is for.
            if ($unverifiedRequest !== null) {
                $requestId = $this->createUnverifiedRequest($unverifiedRequest, $actor)->getKey();
            }

            if ($requestId !== null) {
                // R4.1/R5.1: bind the request as a whole. No slot is touched
                // here — slot resolution happens at collection (R4.2.1).
                // Type/rh compatibility is deliberately NOT checked at
                // intake: the donor's actual type is only known after
                // WAITING_INITIAL_SCREENING, which is exactly the point at
                // which staff may retarget the attempt (R4.1).
                // An existing request chosen by staff may never be an unverified
                // facility's (R5.2); the one created just above is the exception.
                if ($unverifiedRequest !== null) {
                    // The paper names a blood type, so a donor whose own is on record must be of it.
                    $this->targets->assertDonorMatches($donor, $this->targets->lockRequest($requestId, $bloodBank));
                } else {
                    // A type already on record is checked here; one that is not is met at initial screening.
                    $this->targets->assertDonorMatches($donor, $this->targets->lockRequestForNewTarget($requestId, $bloodBank));
                }
            } else {
                $this->targets->lockWalkinDestination($walkinIntendedBsfId, $bloodBank);
            }

            // The attempt began when staff say it did (they may be recording afterwards, and
            // the system does not refuse for that), never in the future and never before the
            // donor could have donated. One moment, written to both the attempt and its
            // APPLIED entry.
            $recordedAt = now();
            $startedAt = $this->assertStartedAt($donor, $startedAt, $recordedAt);

            // R4.1: a donor of 16 or 17 on the day the attempt began cannot start one without a parent's consent.
            $needsConsent = filled($donor->profile?->birthdate) && DonorAge::needsParentalConsent($donor->profile->birthdate, $startedAt);

            if ($needsConsent && ! $parentalConsent) {
                throw ValidationException::withMessages(['parental_consent' => self::parentalConsentMessage()]);
            }

            // R5.3 (drafted): a drive link asserts this facility took part and that the drive
            // has started and was not cancelled. The attempt's own time is not held to the
            // drive's hours; being outside them is recorded on the entry, not refused.
            $drive = $this->driveLinks->assertLinkableWhenPresent($fromBloodDriveId, $bloodBank);

            return $this->createAttemptWithApplicationEvent(
                $donor,
                $bloodBank,
                $actor,
                $fromBloodDriveId,
                $requestId,
                $walkinIntendedBsfId,
                $startedAt,
                $recordedAt,
                $drive !== null && ! $drive->containsTime($startedAt),
                $walkinCollectionPath,
                $walkinBloodType,
                $walkinRhFactor,
                // R4.1: kept only for a donor of 16 or 17 on the day of the attempt, whatever was passed.
                $needsConsent,
            );
        });
    }

    /** What is said when a donor of 16 or 17 has no parent's consent: the wizard and the action use the same words. */
    public static function parentalConsentMessage(): string
    {
        return 'A parent\'s consent is required for a donor under 18.';
    }

    /**
     * @throws ValidationException when the stated start is in the future, or before the
     *                             first day the donor could have donated
     */
    private function assertStartedAt(Donor $donor, ?Carbon $startedAt, Carbon $recordedAt): Carbon
    {
        if ($startedAt === null) {
            return $recordedAt;
        }

        if ($startedAt->gt($recordedAt)) {
            throw ValidationException::withMessages([
                'started_at' => 'The attempt cannot have started in the future.',
            ]);
        }

        $earliest = $donor->standing()->earliestEligibleOn();

        if ($earliest !== null && $startedAt->lt($earliest->startOfDay())) {
            throw ValidationException::withMessages([
                'started_at' => 'This donor could not donate before '.$earliest->format('M j, Y').', so the attempt cannot have started earlier.',
            ]);
        }

        return $startedAt;
    }

    private function assertDonorCanStartAttempt(Donor $donor): void
    {
        // R4.2.4: a deferred donor is not collected from. A TEMPORARY deferral
        // stops blocking on its own once its date passes; the other two only
        // end when an administrator lifts them.
        if ($donor->isDeferred()) {
            throw ValidationException::withMessages([
                'donor_id' => 'This donor is deferred and cannot start a donation attempt.',
            ]);
        }

        // R4.1: past the oldest age to donate. Nothing lifts it, so it is said before the rest.
        if ($donor->eligibility()['too_old']) {
            throw ValidationException::withMessages([
                'donor_id' => 'This donor is over the age limit for donating ('.DonorAge::MAXIMUM.').',
            ]);
        }

        if ($this->donorHasOpenAttempt($donor)) {
            throw ValidationException::withMessages([
                // B75: the attempt may be at another bank, which is not named.
                'donor_id' => 'This donor is not available for a donation attempt.',
            ]);
        }

        // R6.3: the standard interval since the last completed donation. Stated
        // here, not only by hiding the start button, so no other way in can
        // start an attempt a donor is not yet eligible for.
        $again = $donor->eligibility()['can_donate_again_on'];

        if ($again !== null) {
            throw ValidationException::withMessages([
                'donor_id' => 'This donor donated recently and can donate again on '.$again->format('M j, Y').'.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $unverifiedRequest
     */
    private function assertSingleTarget(
        ?string $requestId,
        ?int $walkinIntendedBsfId,
        ?array $unverifiedRequest,
    ): void {
        $targetCount = (int) ($requestId !== null)
            + (int) ($walkinIntendedBsfId !== null)
            + (int) ($unverifiedRequest !== null);

        if ($targetCount <= 1) {
            return;
        }

        throw ValidationException::withMessages([
            'request_id' => 'A donation attempt can target an existing blood request, walk-in inventory, or an unverified facility\'s paper request - not more than one.',
        ]);
    }

    private function createAttemptWithApplicationEvent(
        Donor $donor,
        BsfVerified $bloodBank,
        BsfStaffAccount $actor,
        ?int $fromBloodDriveId,
        ?string $requestId,
        ?int $walkinIntendedBsfId,
        Carbon $startedAt,
        Carbon $recordedAt,
        bool $outsideDriveWindow,
        ?string $walkinCollectionPath = null,
        ?string $walkinBloodType = null,
        ?string $walkinRhFactor = null,
        bool $parentalConsent = false,
    ): DonationAttempt {
        $attempt = DonationAttempt::create([
            'donor_id' => $donor->getKey(),
            'from_blood_drive_id' => $fromBloodDriveId,
            'blood_bank_id' => $bloodBank->getKey(),
            'request_id' => $requestId,
            'walkin_intended_bsf_id' => $walkinIntendedBsfId,
            'walkin_collection_path' => $walkinCollectionPath,
            'walkin_blood_type' => $walkinBloodType,
            'walkin_rh_factor' => $walkinRhFactor,
            'parental_consent' => $parentalConsent,
            'status' => DonationAttemptStatus::WaitingInterview,
            'started_at' => $startedAt,
            'created_by' => $actor->getKey(),
            'updated_by' => $actor->getKey(),
        ]);

        $attempt->timeline()->create([
            'action' => DonationAction::Applied,
            'details' => $this->applicationTargetDetails($requestId, $walkinIntendedBsfId)
                + ($startedAt->lt($recordedAt->copy()->subMinute()) ? ['recorded_after_the_fact' => true] : [])
                + ($outsideDriveWindow ? ['outside_drive_window' => true] : []),
            'recorded_by' => $actor->getKey(),
            'occured_at' => $startedAt,
            'created_at' => $recordedAt,
        ]);

        return $attempt->refresh();
    }

    /**
     * @return array{target: array{type: string, request_id?: string, facility_id?: int}}
     */
    private function applicationTargetDetails(?string $requestId, ?int $walkinIntendedBsfId): array
    {
        if ($requestId !== null) {
            return ['target' => ['type' => 'REQUESTED', 'request_id' => $requestId]];
        }

        if ($walkinIntendedBsfId !== null) {
            return ['target' => ['type' => 'WALK_IN_OTHER_FACILITY', 'facility_id' => $walkinIntendedBsfId]];
        }

        return ['target' => ['type' => 'WALK_IN_CURRENT_FACILITY']];
    }

    /**
     * R4.1/R5.2: the paper request, transcribed into the system at intake.
     *
     * The shape is validated by CreateBloodRequestAction, which is also the
     * only place the ≤3-slot rule and the patient-field requirements live - so
     * an intake-created request is byte-for-byte the same kind of row a staff
     * member could have recorded by hand, differing only in being permanently
     * unpublished and exclusive to this one attempt.
     *
     * Nested inside the caller's transaction rather than opening its own, so a
     * refusal on the paper's details leaves no request and no attempt behind.
     */
    private function createUnverifiedRequest(array $unverifiedRequest, BsfStaffAccount $actor): BloodRequest
    {
        $unverifiedBsfId = $unverifiedRequest['from_unverified_bsf_id'] ?? null;

        if (! is_int($unverifiedBsfId) && ! ctype_digit((string) $unverifiedBsfId)) {
            throw ValidationException::withMessages([
                'from_unverified_bsf_id' => 'Select the unverified facility whose paper request this is.',
            ]);
        }

        return $this->createRequest->handle($unverifiedRequest, $actor, (int) $unverifiedBsfId);
    }

    private function authorize(BsfVerified $bloodBank, BsfStaffAccount $actor): void
    {
        $actor->loadMissing('bsfVerified');

        if (
            $actor->suspended
            || $actor->bsfVerified?->status !== BsfStatus::Active
            || ! $actor->canPerformBankOnlyActions()
            || (int) $bloodBank->getKey() !== (int) $actor->bsf_verified_id
        ) {
            throw new AuthorizationException('Only active staff of the blood bank accepting the donation can start an attempt.');
        }
    }

    private function donorHasOpenAttempt(Donor $donor): bool
    {
        // At any facility: a donor has one attempt open at a time across the network, and inside a
        // panel a plain DonationAttempt query is narrowed to the facility the staff member works in.
        return DonationAttempt::query()
            ->withoutGlobalScopes()
            ->where('donor_id', $donor->getKey())
            ->whereIn('status', DonationAttemptStatus::openValues())
            ->exists();
    }
}
