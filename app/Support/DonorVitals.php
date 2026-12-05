<?php

namespace App\Support;

/**
 * R4.1: the limits a donor's measurements at the physical examination and the initial screening
 * must be within for the step to be recorded as passed, in one place for the form and the action.
 *
 * Blood pressure, hemoglobin, pulse, temperature and the weight minimum are the blood bank's own
 * limits (the usual published ones for a whole blood donor, 50 kg and 60–100 bpm among them). The
 * weight maximum and the temperature minimum are the system's own bounds against typing mistakes,
 * not clinical limits.
 *
 * A donor outside a limit cannot be recorded as passing; staff defer them instead. A physician
 * who would accept someone outside these limits cannot do so here: this is a known limitation
 * (decisions.md, R4.1).
 */
final class DonorVitals
{
    public const TEMPERATURE_C = [34.0, 37.5];

    public const PULSE_BPM = [60, 100];

    public const WEIGHT_KG = [50, 500];

    public const SYSTOLIC_MMHG = [90, 170];

    public const DIASTOLIC_MMHG = [60, 120];

    /** Initial screening: the blood bank's range for a donor of each sex (males 135–185 g/L, females 125–176 g/L). */
    public const HEMOGLOBIN_G_DL = [
        'MALE' => [13.5, 18.5],
        'FEMALE' => [12.5, 17.6],
    ];

    /**
     * ⚠️ DRAFTED BY AGENT — NOT YET CONFIRMED (owner direction): what each box starts on, so the
     * usual donor needs no typing. The ideal resting value where there is one (blood pressure, temperature,
     * pulse); the lowest value that is still acceptable where the limit is a minimum (weight, and hemoglobin,
     * which is the minimum for the donor's sex, see startingValues()). Staff change what differs.
     *
     * @var array<string, int|float>
     */
    public const STARTING_VALUES = [
        'blood_pressure_systolic' => 120,
        'blood_pressure_diastolic' => 80,
        'temperature_c' => 36.6,
        'pulse_rate_bpm' => 72,
        'weight_kg' => 50,
        'hemoglobin' => 12.5,
    ];

    /**
     * The starting values of the boxes one stage asks, by field name. Hemoglobin starts on the
     * lowest value accepted for the donor's sex.
     *
     * @param  list<string>  $fields
     * @return array<string, int|float>
     */
    public static function startingValues(array $fields, mixed $sex = null): array
    {
        $values = array_intersect_key(self::STARTING_VALUES, array_flip($fields));

        if (array_key_exists('hemoglobin', $values)) {
            $values['hemoglobin'] = self::hemoglobinLimits($sex)[0];
        }

        return $values;
    }

    /**
     * The hemoglobin range for a donor's sex, given as the value on the profile (a string or its enum).
     * Every profile has a sex (MALE or FEMALE); the female range is only a fallback that cannot be reached.
     *
     * @return array{0: float, 1: float}
     */
    public static function hemoglobinLimits(mixed $sex): array
    {
        $key = self::sexKey($sex);

        return self::HEMOGLOBIN_G_DL[$key] ?? self::HEMOGLOBIN_G_DL['FEMALE'];
    }

    /**
     * The rules for the numeric measurements. Blood pressure is checked by `bloodPressureErrors()`.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'temperature_c' => ['required', 'numeric', 'between:'.self::TEMPERATURE_C[0].','.self::TEMPERATURE_C[1]],
            'pulse_rate_bpm' => ['required', 'integer', 'between:'.self::PULSE_BPM[0].','.self::PULSE_BPM[1]],
            'weight_kg' => ['required', 'numeric', 'between:'.self::WEIGHT_KG[0].','.self::WEIGHT_KG[1]],
            'blood_pressure_mmhg' => ['required', 'string', 'regex:/^\d{2,3}\/\d{2,3}$/'],
        ];
    }

    private static function sexKey(mixed $sex): string
    {
        return strtoupper((string) ($sex instanceof BackedEnum ? $sex->value : $sex));
    }

    /** What is said when the hemoglobin is outside the range for the donor's sex. */
    public static function hemoglobinMessage(mixed $sex): string
    {
        [$min, $max] = self::hemoglobinLimits($sex);
        $key = self::sexKey($sex);

        return 'The hemoglobin must be between '.$min.' and '.$max.' g/dL for a '.($key === 'MALE' ? 'male' : 'female').' donor.';
    }

    /**
     * What is said when a measurement is outside its limit, by form field. The browser shows the
     * same words as soon as staff leave the box (`public/js/app/vitals-validate.js`), and the
     * server says them again if a value gets past.
     *
     * @return array<string, string>
     */
    public static function fieldMessages(): array
    {
        return [
            'temperature_c' => 'The temperature must be between '.self::TEMPERATURE_C[0].' and '.self::TEMPERATURE_C[1].' °C.',
            'pulse_rate_bpm' => 'The pulse must be between '.self::PULSE_BPM[0].' and '.self::PULSE_BPM[1].' bpm.',
            'weight_kg' => 'The weight must be between '.self::WEIGHT_KG[0].' and '.self::WEIGHT_KG[1].' kg.',
            'blood_pressure_systolic' => 'The systolic pressure must be between '.self::SYSTOLIC_MMHG[0].' and '.self::SYSTOLIC_MMHG[1].' mmHg.',
            'blood_pressure_diastolic' => 'The diastolic pressure must be between '.self::DIASTOLIC_MMHG[0].' and '.self::DIASTOLIC_MMHG[1].' mmHg, and lower than the systolic.',
        ];
    }

    /**
     * The rules for the initial screening's measurements, for a donor of this sex.
     *
     * @return array<string, list<string>>
     */
    public static function screeningRules(mixed $sex): array
    {
        [$min, $max] = self::hemoglobinLimits($sex);

        return [
            'hemoglobin' => ['required', 'numeric', 'between:'.$min.','.$max],
        ];
    }

    /** @return array<string, string> */
    public static function screeningMessages(mixed $sex): array
    {
        return [
            'hemoglobin.between' => self::hemoglobinMessage($sex),
            'hemoglobin.numeric' => self::hemoglobinMessage($sex),
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        $field = self::fieldMessages();

        return [
            'temperature_c.between' => $field['temperature_c'],
            'temperature_c.numeric' => $field['temperature_c'],
            'pulse_rate_bpm.between' => $field['pulse_rate_bpm'],
            'pulse_rate_bpm.integer' => $field['pulse_rate_bpm'],
            'weight_kg.between' => $field['weight_kg'],
            'weight_kg.numeric' => $field['weight_kg'],
            'blood_pressure_mmhg.regex' => 'Write the blood pressure as systolic/diastolic, for example 120/80.',
        ];
    }

    /** The two numbers of "120/80", or null if it is not written that way. */
    public static function parseBloodPressure(?string $value): ?array
    {
        if (! preg_match('/^(\d{2,3})\/(\d{2,3})$/', (string) $value, $found)) {
            return null;
        }

        return [(int) $found[1], (int) $found[2]];
    }

    /** What is wrong with a blood pressure written "systolic/diastolic", or null if it is within the limits. */
    public static function bloodPressureError(string $value): ?string
    {
        [$systolic, $diastolic] = self::parseBloodPressure($value) ?? [null, null];

        if ($systolic === null) {
            return null; // the format rule reports it
        }

        $ok = $systolic >= self::SYSTOLIC_MMHG[0] && $systolic <= self::SYSTOLIC_MMHG[1]
            && $diastolic >= self::DIASTOLIC_MMHG[0] && $diastolic <= self::DIASTOLIC_MMHG[1]
            && $diastolic < $systolic;

        return $ok ? null : 'The blood pressure must be '.self::SYSTOLIC_MMHG[0].' to '.self::SYSTOLIC_MMHG[1].' systolic and '
            .self::DIASTOLIC_MMHG[0].' to '.self::DIASTOLIC_MMHG[1].' diastolic (mmHg).';
    }
}
