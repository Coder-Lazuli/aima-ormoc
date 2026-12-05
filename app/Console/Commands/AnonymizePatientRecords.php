<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AnonymizePatientRecords extends Command
{
    /**
     * R2.7 — Scheduled compliance job: NULL the patient-identifying name
     * fields on blood_requests once the request's own last-activity anchor
     * is more than 10 years old.
     *
     * A patient's name lives on blood_requests (and on the facility's list of patients, R5.6); it is never
     * duplicated onto blood_units or a separate crossmatching record. Every other column on the
     * row is left untouched — the DB query builder's update() does not
     * touch updated_at, so the anchor column keeps its original value — and
     * there is no interaction with audits: patients are never an audits
     * subject or actor.
     */
    protected $signature = 'patient-data:anonymize';

    protected $description = 'Anonymize the patient name on blood requests inactive for over 10 years';

    private const RETENTION_YEARS = 10;

    private const PATIENT_FIELDS = [
        'patient_name' => null,
        // R5.6: and the pointer to the patient on the facility's list.
        'patient_id' => null,
        // R5.1: the physician who ordered the request goes with the patient's name, and so does the pointer to the person.
        'physician' => null,
        'physician_personnel_id' => null,
    ];

    public function handle(): int
    {
        $cutoff = now()->subYears(self::RETENTION_YEARS);

        $anonymized = DB::table('blood_requests')
            ->where('updated_at', '<=', $cutoff->toDateTimeString())
            ->update(self::PATIENT_FIELDS);

        // R5.6: then a patient on a facility's list is deleted when no request names them any more and they were blocked or have gone
        // unchanged for 10 years, so their sex and birthdate go with the name. The audits about a patient hold no name or fact to scrub.
        $deleted = DB::table('patients')
            ->whereNotExists(fn ($named) => $named->selectRaw('1')->from('blood_requests as r')->whereColumn('r.patient_id', 'patients.id'))
            ->where(fn ($spent) => $spent->whereNotNull('blocked_at')->orWhere('updated_at', '<=', $cutoff->toDateTimeString()))
            ->delete();

        $this->info("Anonymized patient data on {$anonymized} blood request(s) and deleted {$deleted} patient(s) (cutoff {$cutoff->toDateString()}).");

        return Command::SUCCESS;
    }
}
