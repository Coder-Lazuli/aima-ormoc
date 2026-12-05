<?php

namespace App\Actions;

use App\Enums\BsfStatus;
use App\Enums\DeferralSeverity;
use App\Enums\DonationAction;
use App\Models\BsfStaffAccount;
use App\Models\DonationAttempt;
use App\Services\Donors\DonorBloodTypeRecord;
use App\Services\FacilityPersonnelDirectory;
use App\Support\DonationStageRules;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * R4.1 (drafted): a stage of an open donation attempt that was recorded as passed is corrected, while the attempt is
 * still open. Two ways, both appended and neither erasing what was recorded:
 *
 *  - the stage passed, but a value was wrong: the stage's values (who did it, and its measurements) are replaced by
 *    values that still pass, under the stage's own limits, and one entry in the attempt's log keeps what they were,
 *    who changed them and why. Nothing else moves: the attempt's stage, the donor and every date stay as they were.
 *  - the stage did not pass after all: that is a deferral, recorded as any other through RecordDonationDeferralAction
 *    and naming the stage it concerns. The values recorded before stay on the attempt as recorded.
 *
 * The initial screening's blood type is corrected too (B29): the donor's record follows it. The collection is not.
 */
class CorrectDonationStageAction
{
    public function __construct(
        private readonly RecordDonationDeferralAction $deferrals,
        private readonly FacilityPersonnelDirectory $personnel,
        private readonly DonorBloodTypeRecord $bloodTypes,
    ) {}

    /**
     * The stage's values replaced by passing ones.
     *
     * @param  array<string, mixed>  $data  the stage's fields and the `reason`
     */
    public function handle(
        DonationAttempt $attempt,
        DonationAction $stage,
        array $data,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
    ): DonationAttempt {
        return DB::transaction(function () use ($attempt, $stage, $data, $actor, $baseVersion): DonationAttempt {
            $attempt = DonationAttempt::query()
                ->whereKey($attempt->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertVersion($attempt, $baseVersion);
            $this->authorize($attempt, $actor);
            $this->assertCorrectable($attempt, $stage);

            $reason = trim((string) ($data['reason'] ?? ''));

            if ($reason === '' || mb_strlen($reason) > 2000) {
                throw ValidationException::withMessages([
                    'reason' => 'Why the result is being corrected is required, in at most 2000 characters.',
                ]);
            }

            $screening = $stage === DonationAction::PassedInitialScreening;

            if ($screening) {
                $data = $this->withBloodGroup($data, $attempt);
            }

            $validated = DonationStageRules::validate($stage, $data, $attempt->donor?->profile?->sex, bloodType: $screening);
            $values = array_intersect_key($validated, array_flip(DonationStageRules::correctableFields($stage)));
            $values = $this->namedPeople($attempt, $actor, $values);
            $changes = $this->changes($attempt, $stage, $values);

            // B29: the blood type is part of the screening; it is logged as one value, "O+".
            $bloodChanged = $screening
                && ($validated['blood_type'] !== $attempt->blood_type || $validated['rh_factor'] !== $attempt->rh_factor);

            if ($bloodChanged) {
                $changes['blood_group'] = [
                    'from' => $this->label($attempt->blood_type, $attempt->rh_factor),
                    'to' => $this->label($validated['blood_type'], $validated['rh_factor']),
                ];
                $values['blood_type'] = $validated['blood_type'];
                $values['rh_factor'] = $validated['rh_factor'];
            }

            if ($changes === []) {
                throw ValidationException::withMessages([
                    'reason' => 'Nothing was changed.',
                ]);
            }

            $attempt->update([
                ...$values,
                'updated_at' => now(),
                'updated_by' => $actor->getKey(),
                'version' => $attempt->version + 1,
            ]);

            // What the log keeps is what is now stored (65.00, not the 65 that was typed).
            $attempt->refresh();

            foreach (array_keys($changes) as $field) {
                if ($field !== 'blood_group' && ! in_array($field, DonationAttempt::PERSONNEL_COLUMNS, true)) {
                    $changes[$field]['to'] = $attempt->{$field};
                }
            }

            // B29: the donor's record follows the screening, here as when it was recorded.
            if ($bloodChanged && ($donor = $attempt->donor()->lockForUpdate()->first()) !== null) {
                $this->bloodTypes->followScreening($donor, $attempt->blood_type, $attempt->rh_factor, $actor, $attempt);
            }

            // A note in the log, at the time it was made: the result's own entry stays where it was.
            $attempt->timeline()->create([
                'action' => DonationAction::StageCorrected,
                'details' => [
                    'stage' => DonationStageRules::stageKey($stage),
                    'reason' => $reason,
                    'changes' => $changes,
                ],
                'recorded_by' => $actor->getKey(),
                'occured_at' => now(),
            ]);

            return $attempt->refresh();
        });
    }

    /**
     * The stage did not pass: a deferral that says which stage it corrects. Its length counts from the time stated, which
     * is never before the attempt's latest step, so it comes last in the log.
     */
    public function defer(
        DonationAttempt $attempt,
        DonationAction $stage,
        DeferralSeverity $severity,
        string $outcomeNotes,
        BsfStaffAccount $actor,
        ?int $baseVersion = null,
        mixed $amount = null,
        mixed $unit = null,
        ?CarbonInterface $occurredAt = null,
    ): DonationAttempt {
        $this->assertCorrectable(DonationAttempt::query()->findOrFail($attempt->getKey()), $stage);

        return $this->deferrals->handle(
            $attempt,
            $severity,
            $outcomeNotes,
            $actor,
            $baseVersion,
            $amount,
            $unit,
            $occurredAt,
            corrects: DonationStageRules::stageKey($stage),
        );
    }

    /** Whether the stage was passed on this attempt, open or ended: the page shows Correct there, usable or not. */
    public static function hasResult(DonationAttempt $attempt, DonationAction $stage): bool
    {
        return in_array($stage, DonationStageRules::passedStages($attempt->status), true)
            || $attempt->timeline->contains(fn ($entry): bool => $entry->action === $stage);
    }

    /** Why the stage cannot be corrected now, or null when it can: the button's hover and the refusal say the same. */
    public static function blockedReason(DonationAttempt $attempt, DonationAction $stage): ?string
    {
        return match (true) {
            ! $attempt->status->isOpen() => 'This attempt has ended and can no longer be changed.',
            ! in_array($stage, DonationStageRules::passedStages($attempt->status), true) => 'That stage has not been passed yet, so there is no result to correct.',
            default => null,
        };
    }

    public static function canCorrect(DonationAttempt $attempt, DonationAction $stage): bool
    {
        return self::blockedReason($attempt, $stage) === null;
    }

    private function assertCorrectable(DonationAttempt $attempt, DonationAction $stage): void
    {
        if (($reason = self::blockedReason($attempt, $stage)) !== null) {
            throw ValidationException::withMessages(['status' => $reason]);
        }
    }

    /**
     * What the correction changes, as it will read in the log: each column that now holds another value, with the one it
     * held. A person is compared by the name the roster holds, but the log says only that the person was changed, never the
     * names (R3.8): a rename or a merge could not reach a name kept there, and nothing would clear it when the personnel are
     * anonymized.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array{from: mixed, to: mixed}|array{changed: true}>
     */
    private function changes(DonationAttempt $attempt, DonationAction $stage, array $values): array
    {
        $changes = [];

        foreach (DonationStageRules::correctableFields($stage) as $field) {
            if (! array_key_exists($field, $values)) {
                continue;
            }

            $from = $attempt->{$field};
            $to = $values[$field];

            if (is_numeric($from) && is_numeric($to) ? (float) $from === (float) $to : trim((string) $from) === trim((string) $to)) {
                continue;
            }

            $changes[$field] = in_array($field, DonationAttempt::PERSONNEL_COLUMNS, true)
                ? ['changed' => true]
                : ['from' => $from, 'to' => $to];
        }

        return $changes;
    }

    /**
     * The person each "by" field names, found on the facility's roster or added to it, as a recorded stage does.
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
     * B29: the screening's blood type as the form sends it, one of the eight ("O+"), or the one recorded when none is
     * sent. A donation the facility asked a type for keeps that type: another is a change of target, as when recording.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withBloodGroup(array $data, DonationAttempt $attempt): array
    {
        $group = (string) ($data['blood_group'] ?? '');
        $recorded = $this->label($attempt->blood_type, $attempt->rh_factor);

        // A request's own type, or the type another facility asked for: another result is a change of target.
        $request = $attempt->request_id === null ? null : $attempt->request;
        $wanted = match (true) {
            $request !== null => $this->label((string) $request->blood_type, (string) $request->rh_factor),
            $attempt->request_id === null && $attempt->walkin_blood_type !== null && $attempt->walkin_rh_factor !== null => $this->label($attempt->walkin_blood_type, $attempt->walkin_rh_factor),
            default => null,
        };

        if ($wanted !== null && $group !== '' && $group !== $wanted) {
            throw ValidationException::withMessages([
                'blood_group' => $request !== null
                    ? "This donation is for a blood request of {$wanted}. If the donor's result is another type, change the target first."
                    : "The facility this donation is for asked for {$wanted}. To record another type, change the target first.",
            ]);
        }

        $group = $group === '' ? $recorded : $group;

        if (! preg_match('/^(AB|A|B|O)([+-])$/', $group, $found)) {
            throw ValidationException::withMessages(['blood_group' => 'Choose a blood type.']);
        }

        $data['blood_type'] = $found[1];
        $data['rh_factor'] = $found[2] === '+' ? 'POSITIVE' : 'NEGATIVE';

        return $data;
    }

    private function label(?string $type, ?string $rhFactor): string
    {
        return $type === null ? '' : $type.($rhFactor === 'POSITIVE' ? '+' : '-');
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
            throw new AuthorizationException('Only active staff of the blood bank holding this attempt can correct it.');
        }
    }
}
