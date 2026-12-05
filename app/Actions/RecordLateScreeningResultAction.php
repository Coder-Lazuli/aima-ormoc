<?php

namespace App\Actions;

use App\Enums\BsfStatus;
use App\Enums\DonationAction;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Models\Donor;
use App\Services\Donors\DonorBloodTypeRecord;
use App\Services\FacilityPersonnelDirectory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.1 (B29, drafted): the initial screening's result, recorded after the attempt ended without one: the donor was waiting
 * for the initial screening and the attempt ended for some reason (they were told they did not fit the request and
 * cancelled, say), but the test had been done.
 *
 * It is a record, not a step: nothing is passed, nobody is deferred, and the attempt's status, end time and outcome notes
 * stay as they were. What was found goes on the attempt (who screened, the blood type, the hemoglobin as measured, with no
 * limit to pass) and one entry in its log. It is recorded once, and never edited.
 *
 * The donor's recorded blood type follows it only when no more recent result is on record, at this bank or any other
 * (DonorBloodTypeRecord): a donor who has donated elsewhere since keeps what that screening found.
 */
class RecordLateScreeningResultAction
{
    public const NONE = 'NONE';

    public function __construct(
        private readonly FacilityPersonnelDirectory $personnel,
        private readonly DonorBloodTypeRecord $bloodTypes,
    ) {}

    /**
     * @param  array<string, mixed>  $data  screened_by (the person chosen from the list), blood_group ("O+" or "NONE"), hemoglobin, occurred_at
     */
    public function handle(
        DonationAttempt $attempt,
        array $data,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
    ): DonationAttempt {
        return DB::transaction(function () use ($attempt, $data, $actor, $baseVersion): DonationAttempt {
            $attempt = DonationAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($attempt, $baseVersion);
            $this->authorize($attempt, $actor);

            if (($reason = self::blockedReason($attempt)) !== null) {
                throw ValidationException::withMessages(['status' => $reason]);
            }

            $validated = $this->validate($data, $attempt);
            $found = $validated['blood_group'];
            $type = $found === null ? null : substr($found, 0, -1);
            $rh = $found === null ? null : (str_ends_with($found, '+') ? 'POSITIVE' : 'NEGATIVE');

            $person = $this->personnel->resolve($attempt->blood_bank_id, $validated['screened_by'], $actor, 'screened_by');

            $attempt->update([
                'screened_by' => $person->name,
                'screened_by_personnel_id' => $person->getKey(),
                ...($found === null ? [] : ['blood_type' => $type, 'rh_factor' => $rh]),
                ...($validated['hemoglobin'] === null ? [] : ['hemoglobin' => $validated['hemoglobin']]),
                'updated_at' => now(),
                'updated_by' => $actor->getKey(),
                'version' => $attempt->version + 1,
            ]);

            $donorRecord = null;

            if ($found !== null && ($donor = $attempt->donor()->lockForUpdate()->first()) !== null) {
                $donorRecord = $this->followDonor($donor, $type, $rh, $validated['occurred_at'], $actor, $attempt);
            }

            $attempt->timeline()->create([
                'action' => DonationAction::ScreeningResultRecorded,
                'details' => array_filter([
                    'stage' => 'screening',
                    'blood_type' => $found,
                    'hemoglobin' => $validated['hemoglobin'],
                    'donor_record' => $donorRecord,
                ], fn (mixed $value): bool => $value !== null),
                'recorded_by' => $actor->getKey(),
                'occured_at' => $validated['occurred_at'],
            ]);

            return $attempt->refresh();
        });
    }

    /** What the log says of the donor's record: the words a reader can use, never the type it held. */
    private function followDonor(Donor $donor, string $type, string $rh, Carbon $at, BsfStaffAccount $actor, DonationAttempt $attempt): string
    {
        $same = $donor->blood_type === $type && $donor->rh_factor === $rh;

        if (! $this->bloodTypes->followLateResult($donor, $type, $rh, $at, $actor, $attempt)) {
            return 'Not changed: a more recent result is on record.';
        }

        return $same ? 'Already the same.' : 'Updated.';
    }

    /**
     * Why the result cannot be recorded now, or null when it can: the attempt has ended, never recorded a result for the
     * initial screening, and has not had one recorded since. The button's hover and the refusal say the same.
     */
    public static function blockedReason(DonationAttempt $attempt): ?string
    {
        return match (true) {
            $attempt->status->isOpen() => 'This attempt is still open: record the initial screening as a stage.',
            $attempt->timeline()->where('action', DonationAction::ScreeningResultRecorded->value)->exists() => 'A result was already recorded for this attempt, and cannot be changed.',
            $attempt->blood_type !== null || $attempt->timeline()->where('action', DonationAction::PassedInitialScreening->value)->exists() => 'This attempt already has an initial screening result.',
            ! self::reachedScreening($attempt) => 'This attempt ended before the donor was waiting for the initial screening.',
            default => null,
        };
    }

    /**
     * Whether the page offers the button at all: an attempt that ended while the donor was waiting for the initial screening
     * (the interview, the examination and the checkup passed, the screening not), whatever ended it.
     */
    public static function isOffered(DonationAttempt $attempt): bool
    {
        return ! $attempt->status->isOpen() && self::reachedScreening($attempt);
    }

    /** The donor passed the three stages before the screening, and the screening itself was never passed. */
    private static function reachedScreening(DonationAttempt $attempt): bool
    {
        $passed = $attempt->timeline()->whereIn('action', [
            DonationAction::PassedInterview->value,
            DonationAction::PassedPhysicalExamination->value,
            DonationAction::PassedCheckup->value,
            DonationAction::PassedInitialScreening->value,
        ])->pluck('action')->map(fn ($action): string => $action instanceof DonationAction ? $action->value : (string) $action);

        return $passed->contains(DonationAction::PassedCheckup->value) && ! $passed->contains(DonationAction::PassedInitialScreening->value);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{screened_by: int|string|array<string, mixed>, blood_group: ?string, hemoglobin: ?string, occurred_at: Carbon}
     */
    private function validate(array $data, DonationAttempt $attempt): array
    {
        $group = (string) ($data['blood_group'] ?? self::NONE);
        $group = $group === '' ? self::NONE : $group;
        $hemoglobin = filled($data['hemoglobin'] ?? null) ? $data['hemoglobin'] : null;

        $errors = [];

        // Who screened it is a person chosen from the facility's list (or added there), as a stage's person is.
        $screenedBy = $data['screened_by'] ?? null;

        if ($screenedBy === null || (! is_array($screenedBy) && trim((string) $screenedBy) === '')) {
            $errors['screened_by'] = 'Who did the screening is required.';
        }

        if ($group !== self::NONE && ! preg_match('/^(AB|A|B|O)[+-]$/', $group)) {
            $errors['blood_group'] = 'Choose a blood type, or that the result was not reached.';
        }

        if ($hemoglobin !== null && (! is_numeric($hemoglobin) || (float) $hemoglobin <= 0 || (float) $hemoglobin > 30)) {
            $errors['hemoglobin'] = 'Hemoglobin is a number of g/dL between 0 and 30.';
        }

        if ($group === self::NONE && $hemoglobin === null && ! isset($errors['blood_group']) && ! isset($errors['hemoglobin'])) {
            $errors['blood_group'] = 'Give the blood type, the hemoglobin or both: there is no result to record.';
        }

        $at = null;

        try {
            $at = Carbon::parse((string) ($data['occurred_at'] ?? ''));
        } catch (\Throwable) {
            $errors['occurred_at'] = 'When the result was found is required.';
        }

        if ($at !== null) {
            $start = $attempt->started_at?->copy()->startOfMinute();
            $end = $attempt->ended_at ?? now();

            if ($at->isFuture()) {
                $errors['occurred_at'] = 'The result cannot have been found in the future.';
            } elseif ($start !== null && $at->lessThan($start)) {
                $errors['occurred_at'] = 'The result cannot be from before the attempt started.';
            } elseif ($at->greaterThan($end->copy()->endOfMinute())) {
                $errors['occurred_at'] = 'The result must be from while the attempt was open: it cannot be later than the attempt\'s end.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'screened_by' => is_array($screenedBy) ? $screenedBy : trim((string) $screenedBy),
            'blood_group' => $group === self::NONE ? null : $group,
            'hemoglobin' => $hemoglobin === null ? null : number_format((float) $hemoglobin, 1, '.', ''),
            'occurred_at' => $at,
        ];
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
            throw new AuthorizationException('Only active staff of the blood bank holding this attempt can record its result.');
        }
    }
}
