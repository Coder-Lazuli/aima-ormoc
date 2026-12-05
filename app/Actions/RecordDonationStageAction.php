<?php

namespace App\Actions;

use App\Enums\BsfStatus;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Services\BloodRequests\UnverifiedRequestSettler;
use App\Services\Donations\DonationTargetService;
use App\Services\Donors\DonorBloodTypeRecord;
use App\Services\FacilityPersonnelDirectory;
use App\Support\DonationEventTime;
use App\Support\DonationStageRules;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordDonationStageAction
{
    public function __construct(
        private readonly RecordDonationDeferralAction $deferrals,
        private readonly CompleteDonationAction $completion,
        private readonly UnverifiedRequestSettler $unverified,
        private readonly FacilityPersonnelDirectory $personnel,
        private readonly DonationTargetService $targets,
        private readonly DonorBloodTypeRecord $bloodTypes,
    ) {}

    public function handle(
        DonationAttempt $attempt,
        DonationAction $action,
        array $data,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
        ?CarbonInterface $occurredAt = null,
    ): DonationAttempt {
        // B93: initial screening and collection are not passed while the request cannot take the blood. A failed
        // result and a cancellation are never held back.
        if (in_array($action, [DonationAction::PassedInitialScreening, DonationAction::Donated], true)) {
            $this->targets->assertCanPass(DonationAttempt::query()->findOrFail($attempt->getKey()));
        }

        if ($action === DonationAction::Donated) {
            return $this->completion->handle($attempt, $data, $actor, $baseVersion, $occurredAt);
        }

        if ($action === DonationAction::Deferred) {
            $severity = DeferralSeverity::tryFrom((string) ($data['severity'] ?? ''));
            $notes = (string) ($data['outcome_notes'] ?? '');

            if ($severity === null || trim($notes) === '') {
                throw ValidationException::withMessages([
                    'outcome_notes' => 'A deferral severity and outcome notes are required.',
                ]);
            }

            // A deferral may be recorded after the fact: its length counts from the time stated.
            $column = $attempt->status->personColumn();

            return $this->deferrals->handle(
                $attempt,
                $severity,
                $notes,
                $actor,
                $baseVersion,
                $data['amount'] ?? null,
                $data['unit'] ?? null,
                $occurredAt,
                $column !== null ? ($data[$column] ?? null) : null,
            );
        }

        return DB::transaction(function () use ($attempt, $action, $data, $actor, $baseVersion, $occurredAt): DonationAttempt {
            $attempt = DonationAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($attempt, $baseVersion);
            $this->authorize($attempt, $actor);

            $this->assertTransitionAllowed($attempt, $action);
            $validated = $this->validate($action, $data, $attempt);

            // When the step happened: now, or the time staff state (never in the future, never
            // before the previous event). $recordedAt is when it was written.
            $recordedAt = now();
            $at = DonationEventTime::resolve($attempt, $occurredAt, $recordedAt);

            if ($action->isTerminal()) {
                $attempt->update([
                    'status' => $action->terminalStatus(),
                    'ended_at' => $at,
                    'outcome_notes' => $validated['outcome_notes'],
                    'updated_at' => now(),
                    'updated_by' => $actor->getKey(),
                    'version' => $attempt->version + 1,
                ]);

                $this->unverified->releaseFor($attempt, $actor, 'The donation that created this request was cancelled.');
            } else {
                $attempt->update([
                    ...$this->namedPeople($attempt, $actor, $this->stageFields($action, $validated)),
                    'status' => $this->nextStatus($action),
                    'updated_at' => now(),
                    'updated_by' => $actor->getKey(),
                    'version' => $attempt->version + 1,
                ]);
            }

            $this->rememberBloodType($attempt, $action, $validated, $actor);

            $details = DonationEventTime::details($attempt, $at, $recordedAt);

            $attempt->timeline()->create([
                'action' => $action,
                'details' => $details === [] ? null : $details,
                'recorded_by' => $actor->getKey(),
                'occured_at' => $at,
            ]);

            return $attempt->refresh();
        });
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
            throw new AuthorizationException('Only active staff of the blood bank holding this attempt can update it.');
        }
    }

    private function assertTransitionAllowed(DonationAttempt $attempt, DonationAction $action): void
    {
        if (! $attempt->status->isOpen()) {
            throw ValidationException::withMessages([
                'status' => 'This attempt has already been completed and can no longer be changed.',
            ]);
        }

        if ($action->isTerminal()) {
            return;
        }

        if ($action->requiresDetails() || $action === DonationAction::DeferralLifted) {
            throw ValidationException::withMessages([
                'action' => 'This action cannot be recorded as a donation stage.',
            ]);
        }

        if ($attempt->status !== $this->expectedStatus($action)) {
            throw ValidationException::withMessages([
                'status' => "This attempt is not at the expected stage for {$action->getLabel()}.",
            ]);
        }
    }

    private function validate(DonationAction $action, array $data, DonationAttempt $attempt): array
    {
        if ($action === DonationAction::PassedInitialScreening) {
            $data = $this->withBloodGroup($data, $attempt);
        }

        return DonationStageRules::validate($action, $data, $attempt->donor?->profile?->sex);
    }

    /**
     * The blood type of the screening: what staff chose, as one of the eight ("A+" … "O-") or as
     * type and Rh factor, or the donor's own when nothing was chosen (the form always asks, starting
     * on the record's type, so this is for a caller that sends none).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withBloodGroup(array $data, DonationAttempt $attempt): array
    {
        $group = (string) ($data['blood_group'] ?? '');

        // R4.1 (B29): the blood request's own type, or the type asked for by the facility this donation is for (when the
        // donor has none on record), is not chosen at screening: passing confirms it, whatever the form sent. If the
        // donor's result is another type, staff change the target first.
        if (($wanted = app(DonationTargetService::class)->wantedBloodGroup($attempt)) !== null) {
            $group = $wanted;
        }

        if ($group !== '' && preg_match('/^(AB|A|B|O)([+-])$/', $group, $found)) {
            $data['blood_type'] = $found[1];
            $data['rh_factor'] = $found[2] === '+' ? 'POSITIVE' : 'NEGATIVE';

            return $data;
        }

        // Nothing chosen: the donor's own type, when there is one on record.
        $donor = $attempt->donor;

        if (blank($data['blood_type'] ?? null) && blank($data['rh_factor'] ?? null) && $donor?->blood_type !== null && $donor->rh_factor !== null) {
            $data['blood_type'] = $donor->blood_type;
            $data['rh_factor'] = $donor->rh_factor;
        }

        return $data;
    }

    private function expectedStatus(DonationAction $action): DonationAttemptStatus
    {
        return match ($action) {
            DonationAction::PassedInterview => DonationAttemptStatus::WaitingInterview,
            DonationAction::PassedPhysicalExamination => DonationAttemptStatus::WaitingExamination,
            DonationAction::PassedCheckup => DonationAttemptStatus::WaitingCheckup,
            DonationAction::PassedInitialScreening => DonationAttemptStatus::WaitingInitialScreening,
            default => throw new \LogicException("Action {$action->value} has no expected stage."),
        };
    }

    private function nextStatus(DonationAction $action): DonationAttemptStatus
    {
        return match ($action) {
            DonationAction::PassedInterview => DonationAttemptStatus::WaitingExamination,
            DonationAction::PassedPhysicalExamination => DonationAttemptStatus::WaitingCheckup,
            DonationAction::PassedCheckup => DonationAttemptStatus::WaitingInitialScreening,
            DonationAction::PassedInitialScreening => DonationAttemptStatus::WaitingPhlebotomy,
            default => throw new \LogicException("Action {$action->value} has no follow-up stage."),
        };
    }

    private function stageFieldNames(DonationAction $action): array
    {
        return match ($action) {
            DonationAction::PassedInterview => ['interviewed_by'],
            DonationAction::PassedPhysicalExamination => [
                'examined_by',
                'blood_pressure_mmhg',
                'temperature_c',
                'pulse_rate_bpm',
                'weight_kg',
            ],
            DonationAction::PassedCheckup => ['checked_up_by'],
            DonationAction::PassedInitialScreening => [
                'screened_by',
                'blood_type',
                'rh_factor',
                'hemoglobin',
            ],
            default => throw new \LogicException("Action {$action->value} has no attempt stage fields."),
        };
    }

    /**
     * The person each "by" field names, found on the facility's roster or added to it. The
     * column keeps the name as the roster holds it and the twin column points at the person.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function namedPeople(DonationAttempt $attempt, BsfStaffAccount $actor, array $fields): array
    {
        foreach (DonationAttempt::PERSONNEL_COLUMNS as $column) {
            if (! array_key_exists($column, $fields)) {
                continue;
            }

            $person = $this->personnel->resolve($attempt->blood_bank_id, $fields[$column], $actor, $column);

            $fields[$column] = $person->name;
            $fields[$column.'_personnel_id'] = $person->getKey();
        }

        return $fields;
    }

    /**
     * R4.1 (B29): the donor's record follows the screening: the type it found is recorded, and replaces one already on
     * record that differs (the old type is kept in the audit trail).
     *
     * @param  array<string, mixed>  $validated
     */
    private function rememberBloodType(DonationAttempt $attempt, DonationAction $action, array $validated, BsfStaffAccount $actor): void
    {
        if ($action !== DonationAction::PassedInitialScreening) {
            return;
        }

        $donor = $attempt->donor()->lockForUpdate()->first();

        if ($donor === null) {
            return;
        }

        $this->bloodTypes->followScreening($donor, $validated['blood_type'], $validated['rh_factor'], $actor, $attempt);
    }

    private function stageFields(DonationAction $action, array $data): array
    {
        return array_intersect_key($data, array_flip($this->stageFieldNames($action)));
    }
}
