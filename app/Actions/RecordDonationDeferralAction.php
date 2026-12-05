<?php

namespace App\Actions;

use App\Enums\BsfStatus;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\BloodDrives\DriveWillingSweeper;
use App\Services\BloodRequests\UnverifiedRequestSettler;
use App\Services\FacilityPersonnelDirectory;
use App\Support\DeferralPeriod;
use App\Support\DonationEventTime;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordDonationDeferralAction
{
    public function __construct(
        private readonly UnverifiedRequestSettler $unverified,
        private readonly DriveWillingSweeper $sweeper,
        private readonly FacilityPersonnelDirectory $personnel,
    ) {}

    public function handle(
        DonationAttempt $attempt,
        DeferralSeverity $severity,
        string $outcomeNotes,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
        mixed $amount = null,
        mixed $unit = null,
        ?CarbonInterface $occurredAt = null,
        int|string|null $person = null,
        ?string $corrects = null,
    ): DonationAttempt {
        return DB::transaction(function () use ($attempt, $severity, $outcomeNotes, $actor, $baseVersion, $amount, $unit, $occurredAt, $person, $corrects): DonationAttempt {
            $attempt = DonationAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($attempt, $baseVersion);
            $this->authorize($attempt, $actor);
            $this->assertCanBeDeferred($attempt);
            $this->assertValidOutcomeNotes($outcomeNotes);
            // A deferral that corrects a stage already passed is not a step of the stage the donor is at, so it names no one.
            if ($corrects === null) {
                $this->assertPersonNamed($attempt, $person);
            }

            $donor = Donor::query()
                ->whereKey($attempt->donor_id)
                ->lockForUpdate()
                ->firstOrFail();

            // When it happened: now, or the time staff state (never in the future, never before the
            // previous event). The deferral, its length and the attempt's end all count from it.
            $recordedAt = now();
            $at = DonationEventTime::resolve($attempt, $occurredAt, $recordedAt);

            // How long a temporary deferral runs, as staff state it. Without a stated length it is
            // the default; a lasting deferral has none.
            $until = $severity->isTemporary() && ($amount !== null || $unit !== null)
                ? DeferralPeriod::until($at, $amount, $unit)
                : null;

            $this->recordDeferral($attempt, $donor, $severity, $outcomeNotes, $actor, $until, $at, $recordedAt, $person, $corrects);
            $this->unverified->releaseFor($attempt, $actor, 'The donation that created this request ended with a deferral.');

            // R5.3-EX15's DEFERRED trigger, with no drive exception — including
            // for the drive this deferral happened at, because a donor deferred
            // there genuinely is not donating there after all. `fresh()` because
            // applyDeferral() wrote to the row and eligibility is read from it.
            $this->sweeper->afterDeferral($donor->fresh());

            return $attempt->refresh();
        });
    }

    private function assertCanBeDeferred(DonationAttempt $attempt): void
    {
        if ($attempt->status->isOpen()) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => 'This attempt has already been completed and can no longer be changed.',
        ]);
    }

    /** A failure names who did the step, as a pass does (the open statuses all have a step). */
    private function assertPersonNamed(DonationAttempt $attempt, int|string|null $person): void
    {
        $column = $attempt->status->personColumn();

        if ($column === null) {
            return;
        }

        if (trim((string) $person) === '' || mb_strlen((string) $person) > 255) {
            throw ValidationException::withMessages([
                $column => 'Who did this step is required.',
            ]);
        }
    }

    private function assertValidOutcomeNotes(string $outcomeNotes): void
    {
        if (trim($outcomeNotes) !== '' && mb_strlen($outcomeNotes) <= 2000) {
            return;
        }

        throw ValidationException::withMessages([
            'outcome_notes' => 'A deferral reason is required and must not exceed 2000 characters.',
        ]);
    }

    private function recordDeferral(
        DonationAttempt $attempt,
        Donor $donor,
        DeferralSeverity $severity,
        string $outcomeNotes,
        BsfStaffAccount $actor,
        ?CarbonInterface $until,
        Carbon $at,
        Carbon $recordedAt,
        int|string|null $person,
        ?string $corrects = null,
    ): void {
        // The stage the donor was at, and who did it: kept on the attempt like a passed step's person.
        $stage = $attempt->status->stageKey();
        $column = $attempt->status->personColumn();
        $named = [];

        if ($corrects === null && $column !== null && filled($person)) {
            $resolved = $this->personnel->resolve($attempt->blood_bank_id, $person, $actor, $column);
            $named = [$column => $resolved->name, $column.'_personnel_id' => $resolved->getKey()];
        }

        $attempt->update([
            ...$named,
            'status' => DonationAttemptStatus::Deferred,
            'outcome_notes' => $outcomeNotes,
            'ended_at' => $at,
            'updated_at' => now(),
            'updated_by' => $actor->getKey(),
            'version' => $attempt->version + 1,
        ]);

        $donor->applyDeferral($severity, $attempt->getKey(), $at, $until);

        // What the donor row now says: the stated end date, or the later one already in force.
        $attempt->timeline()->create([
            'action' => DonationAction::Deferred,
            'details' => array_filter([
                'severity' => $severity->value,
                'deferred_until' => $donor->refresh()->deferred_until?->toDateString(),
                'stage' => $stage,
                // R4.1: the stage whose recorded pass this deferral says was wrong, when it is not the one the donor was at.
                'corrects' => $corrects,
                ...DonationEventTime::details($attempt, $at, $recordedAt),
            ]),
            'recorded_by' => $actor->getKey(),
            'occured_at' => $at,
        ]);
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
            throw new AuthorizationException('Only active staff of the blood bank holding this attempt can defer it.');
        }
    }
}
