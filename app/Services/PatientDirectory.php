<?php

namespace App\Services;

use App\Models\BsfStaffAccount;
use App\Models\Patient;
use App\Support\NameSuffix;
use App\Support\PersonName;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * R5.6 (drafted, B166): the patients a facility can name on its own blood requests, and how a choice becomes one.
 *
 * The list is the facility's alone: nothing here reads another facility's patients, and the network lists never carry one (R7.4). A
 * facility's patients grow over years, so the list is searched on the server as staff type and offers the first few matches; it is
 * not given to the browser whole, as the short lists of personnel are.
 *
 * A choice is a patient of the facility (the id) or an array of what to add: the four name parts, the sex and the birthdate. Adding
 * a patient who is already on the list (the same six facts) chooses them instead. A patient an administrator has blocked is
 * refused, not added back.
 */
final class PatientDirectory
{
    public const SEXES = ['MALE', 'FEMALE'];

    public const SEARCH_LIMIT = 30;

    /**
     * The patients matching what staff typed, as id => label, alphabetical. Every word typed has to be in the name, in any order.
     * Nothing is offered for a blank search, so the whole list is never read out.
     *
     * @return array<string, string>
     */
    public function search(int|string $bsfVerifiedId, string $term, int $limit = self::SEARCH_LIMIT): array
    {
        $words = array_values(array_filter(explode(' ', (string) PersonName::normalize($term))));

        if ($words === []) {
            return [];
        }

        $query = Patient::query()->forFacility($bsfVerifiedId)->active();

        foreach ($words as $word) {
            $query->where('name', 'like', '%'.addcslashes($word, '\\%_').'%');
        }

        return $query->orderBy('name')->orderBy('birthdate')->limit($limit)->get()
            ->mapWithKeys(fn (Patient $patient): array => [(string) $patient->getKey() => $patient->label()])
            ->all();
    }

    /** The label a chosen patient is shown under, or null when the facility has no such patient. */
    public function labelOf(int|string $bsfVerifiedId, int|string $choice): ?string
    {
        return ctype_digit((string) $choice)
            ? Patient::query()->forFacility($bsfVerifiedId)->find((int) $choice)?->label()
            : null;
    }

    /**
     * The patient a choice stands for at this facility.
     *
     * @param  int|string|Patient|array<string, mixed>  $choice  a patient or its id, or what to add
     * @param  string  $field  the form field a refusal is shown on
     *
     * @throws ValidationException when nothing was chosen, the patient is not on the facility's list or is blocked
     */
    public function resolve(int|string $bsfVerifiedId, int|string|Patient|array $choice, BsfStaffAccount $recorder, string $field = 'patient'): Patient
    {
        if (is_array($choice)) {
            return $this->add($bsfVerifiedId, $choice, $recorder, $field);
        }

        if ($choice instanceof Patient) {
            $choice = $choice->getKey();
        }

        $choice = trim((string) $choice);

        if ($choice === '') {
            throw ValidationException::withMessages([$field => 'Choose the patient.']);
        }

        $patient = ctype_digit($choice) ? Patient::query()->forFacility($bsfVerifiedId)->find((int) $choice) : null;

        if ($patient === null) {
            throw ValidationException::withMessages([$field => 'Choose a patient from the list.']);
        }

        if ($patient->isBlocked()) {
            throw $this->blocked($field);
        }

        return $patient;
    }

    /**
     * Add a patient from the four name parts, the sex and the birthdate, or find the one already on the list with the same.
     *
     * @param  array<string, mixed>  $identity  last_name, first_name, middle_name, suffix, sex, birthdate
     *
     * @throws ValidationException when a fact is missing or wrong, or the patient is blocked
     */
    public function add(int|string $bsfVerifiedId, array $identity, BsfStaffAccount $recorder, string $field = 'patient'): Patient
    {
        $facts = $this->factsOf($identity, $field);
        $key = Patient::keyFor($facts['last_name'], $facts['first_name'], $facts['middle_name'], $facts['suffix'], $facts['sex'], $facts['birthdate']);

        return DB::transaction(function () use ($bsfVerifiedId, $facts, $key, $recorder, $field): Patient {
            $existing = Patient::query()->forFacility($bsfVerifiedId)->where('identity_key', $key)->lockForUpdate()->first();

            if ($existing !== null) {
                return $this->usingExisting($existing, $field);
            }

            try {
                return Patient::query()->create([...$facts, 'bsf_verified_id' => $bsfVerifiedId, 'created_by' => $recorder->getKey()]);
            } catch (QueryException $e) {
                // Two staff added the same new patient at once: the other's entry is the patient.
                $won = Patient::query()->forFacility($bsfVerifiedId)->where('identity_key', $key)->first();

                if ($won === null) {
                    throw $e;
                }

                return $this->usingExisting($won, $field);
            }
        });
    }

    /**
     * Add a patient written as one line (a seeded record, a test): split into the parts as a one-line name is for personnel, with the
     * sex and birthdate given. The forms never use this; they ask for the facts.
     */
    public function fromLine(int|string $bsfVerifiedId, string $line, BsfStaffAccount $recorder, string $sex = 'MALE', string $birthdate = '1990-01-01'): Patient
    {
        $parts = PersonName::fromLine($line);

        return $this->add($bsfVerifiedId, [...$parts, 'first_name' => $parts['first_name'] ?? 'X', 'sex' => $sex, 'birthdate' => $birthdate], $recorder, 'patient');
    }

    private function usingExisting(Patient $existing, string $field): Patient
    {
        if ($existing->isBlocked()) {
            throw $this->blocked($field);
        }

        return $existing;
    }

    /**
     * @param  array<string, mixed>  $identity
     * @return array{last_name: string, first_name: string, middle_name: ?string, suffix: ?string, sex: string, birthdate: string}
     */
    public function factsOf(array $identity, string $field = 'patient'): array
    {
        if (! NameSuffix::isValid($identity['suffix'] ?? null)) {
            throw ValidationException::withMessages([$field => NameSuffix::message()]);
        }

        $parts = PersonName::parts($identity['last_name'] ?? null, $identity['first_name'] ?? null, $identity['middle_name'] ?? null, $identity['suffix'] ?? null);

        if ($parts['last_name'] === null || $parts['first_name'] === null) {
            throw ValidationException::withMessages([$field => 'Give the first name and the last name.']);
        }

        $sex = strtoupper((string) ($identity['sex'] ?? ''));

        if (! in_array($sex, self::SEXES, true)) {
            throw ValidationException::withMessages([$field => 'Give the sex.']);
        }

        return [...$parts, 'sex' => $sex, 'birthdate' => $this->birthdateOf($identity['birthdate'] ?? null, $field)];
    }

    private function birthdateOf(mixed $value, string $field): string
    {
        try {
            $date = filled($value) ? Carbon::parse((string) $value) : null;
        } catch (Throwable) {
            $date = null;
        }

        if ($date === null) {
            throw ValidationException::withMessages([$field => 'Give the birthdate.']);
        }

        if ($date->isAfter(now())) {
            throw ValidationException::withMessages([$field => 'The birthdate cannot be in the future.']);
        }

        return $date->toDateString();
    }

    private function blocked(string $field): ValidationException
    {
        return ValidationException::withMessages([
            $field => 'This patient has been blocked on the facility\'s list. Ask an administrator.',
        ]);
    }
}
