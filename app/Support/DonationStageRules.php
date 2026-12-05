<?php

namespace App\Support;

use App\Enums\DonationAction;
use App\Enums\DonationAttemptStatus;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * R4.1: what a passed stage of a donation attempt takes, in one place: who did it and its measurements, with the limits
 * a result is passed within. Recording a stage and correcting a recorded one both validate here, so a correction can
 * never keep a value the stage itself would have refused.
 */
final class DonationStageRules
{
    /**
     * The form takes blood pressure as two numbers; the record keeps one value, "systolic/diastolic".
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withBloodPressure(array $data): array
    {
        $systolic = trim((string) ($data['blood_pressure_systolic'] ?? ''));
        $diastolic = trim((string) ($data['blood_pressure_diastolic'] ?? ''));

        if (blank($data['blood_pressure_mmhg'] ?? null) && $systolic !== '' && $diastolic !== '') {
            $data['blood_pressure_mmhg'] = $systolic.'/'.$diastolic;
        }

        return $data;
    }

    /**
     * Checks the data of a passed stage, and returns what was validated.
     *
     * @param  array<string, mixed>  $data
     * @param  bool  $bloodType  whether the initial screening's blood type is part of it (type and Rh factor, already split)
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(DonationAction $action, array $data, mixed $sex, bool $bloodType = true): array
    {
        if ($action === DonationAction::PassedPhysicalExamination) {
            $data = self::withBloodPressure($data);
        }

        $validator = Validator::make($data, self::rules($action, $sex, $bloodType), match ($action) {
            DonationAction::PassedPhysicalExamination => DonorVitals::messages(),
            DonationAction::PassedInitialScreening => DonorVitals::screeningMessages($sex),
            default => [],
        });

        if ($action === DonationAction::PassedPhysicalExamination) {
            $validator->after(function ($validator) use ($data): void {
                if ($validator->errors()->has('blood_pressure_mmhg')) {
                    return;
                }

                $error = DonorVitals::bloodPressureError((string) ($data['blood_pressure_mmhg'] ?? ''));

                if ($error !== null) {
                    $validator->errors()->add('blood_pressure_mmhg', $error);
                }
            });
        }

        return $validator->validate();
    }

    /** @return array<string, mixed> */
    public static function rules(DonationAction $action, mixed $sex, bool $bloodType = true): array
    {
        return match ($action) {
            DonationAction::PassedInterview => [
                'interviewed_by' => ['required', 'max:255'],
            ],
            DonationAction::PassedPhysicalExamination => [
                'examined_by' => ['required', 'max:255'],
                ...DonorVitals::rules(),
            ],
            DonationAction::PassedCheckup => [
                'checked_up_by' => ['required', 'max:255'],
            ],
            DonationAction::PassedInitialScreening => [
                'screened_by' => ['required', 'max:255'],
                ...($bloodType ? [
                    'blood_type' => ['required', 'in:A,B,AB,O'],
                    'rh_factor' => ['required', 'in:POSITIVE,NEGATIVE'],
                ] : []),
                ...DonorVitals::screeningRules($sex),
            ],
            DonationAction::DonorCancelled, DonationAction::BloodBankCancelled => [
                'outcome_notes' => ['required', 'string', 'max:2000', 'regex:/\S/'],
            ],
            default => throw new \LogicException("Action {$action->value} cannot be recorded as a donation stage."),
        };
    }

    /**
     * The attempt's own columns a passed stage fills: the person who did it and its measurements. The initial
     * screening's blood type is not among them: the correction handles it as one value (B29), and the donor's record follows.
     *
     * @return list<string>
     */
    public static function correctableFields(DonationAction $action): array
    {
        return match ($action) {
            DonationAction::PassedInterview => ['interviewed_by'],
            DonationAction::PassedPhysicalExamination => ['examined_by', 'blood_pressure_mmhg', 'temperature_c', 'pulse_rate_bpm', 'weight_kg'],
            DonationAction::PassedCheckup => ['checked_up_by'],
            DonationAction::PassedInitialScreening => ['screened_by', 'hemoglobin'],
            default => throw new \LogicException("Action {$action->value} has no correctable fields."),
        };
    }

    /**
     * The stages an attempt standing on $status has already passed, in order: the ones whose record may still be corrected.
     * The collection is not among them: it makes the unit, and ends the attempt.
     *
     * @return list<DonationAction>
     */
    public static function passedStages(DonationAttemptStatus $status): array
    {
        $order = [
            DonationAttemptStatus::WaitingInterview->value => [],
            DonationAttemptStatus::WaitingExamination->value => [DonationAction::PassedInterview],
            DonationAttemptStatus::WaitingCheckup->value => [DonationAction::PassedInterview, DonationAction::PassedPhysicalExamination],
            DonationAttemptStatus::WaitingInitialScreening->value => [DonationAction::PassedInterview, DonationAction::PassedPhysicalExamination, DonationAction::PassedCheckup],
            DonationAttemptStatus::WaitingPhlebotomy->value => [DonationAction::PassedInterview, DonationAction::PassedPhysicalExamination, DonationAction::PassedCheckup, DonationAction::PassedInitialScreening],
        ];

        return $order[$status->value] ?? [];
    }

    /** The stage as a deferral's or a correction's entry names it (the attempt page's anchors use the same words). */
    public static function stageKey(DonationAction $action): string
    {
        return match ($action) {
            DonationAction::PassedInterview => 'interview',
            DonationAction::PassedPhysicalExamination => 'examination',
            DonationAction::PassedCheckup => 'checkup',
            DonationAction::PassedInitialScreening => 'screening',
            default => throw new \LogicException("Action {$action->value} is not a stage that can be corrected."),
        };
    }

    public static function stageLabel(string $key): string
    {
        return match ($key) {
            'interview' => 'Interview',
            'examination' => 'Physical examination',
            'checkup' => 'Checkup',
            'screening' => 'Initial screening',
            'collection' => 'Collection',
            default => ucfirst($key),
        };
    }

    /** What a corrected column is called on the entry that says it changed. */
    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            'interviewed_by' => 'Interviewed by',
            'examined_by' => 'Examined by',
            'checked_up_by' => 'Checked up by',
            'screened_by' => 'Screened by',
            'blood_pressure_mmhg' => 'Blood pressure (mmHg)',
            'temperature_c' => 'Temperature (°C)',
            'pulse_rate_bpm' => 'Pulse rate (bpm)',
            'weight_kg' => 'Weight (kg)',
            'hemoglobin' => 'Hemoglobin (g/dL)',
            'blood_group' => 'Blood type',
            default => ucfirst(str_replace('_', ' ', $field)),
        };
    }
}
