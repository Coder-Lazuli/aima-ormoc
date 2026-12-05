<?php

namespace App\Actions;

use App\Models\BsfVerified;
use Illuminate\Support\Facades\DB;

class ProvisionScarcityThresholdsAction
{
    /**
     * R3.1 / R5.4 — the facility's inventory combinations, one per
     * (blood_type × rh_factor × component) — 4 × 2 × 4 = 32.
     */
    public const BLOOD_TYPES = ['A', 'B', 'AB', 'O'];

    public const RH_FACTORS = ['POSITIVE', 'NEGATIVE'];

    public const COMPONENTS = ['WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA'];

    /**
     * R3.1 — Facility verification auto-provisions one
     * bsf_scarcity_thresholds row per (type × rh_factor × component)
     * combination for the new facility, so the R5.4 label has a
     * configurable threshold to read from the moment the facility exists
     * rather than only once a facility admin first opens the setting.
     *
     * Rows start at the schema defaults (threshold 0; the settings row has
     * quantity not public and public alerts on for every component)
     * with updated_by left NULL: R5.4 restricts *configuring* a threshold to
     * an ADMINISTRATOR-role staff member, and a facility has no staff
     * accounts at all at verification time (R3.3 creates them afterwards).
     * The first real configuration stamps updated_by.
     *
     * Idempotent: a combination that already has a row is left alone, so the
     * seeder can re-run and backfill a facility without touching a threshold
     * its administrator has already configured.
     */
    public function handle(BsfVerified $verified): void
    {
        DB::table('bsf_scarcity_thresholds')->insertOrIgnore($this->rows($verified->id));

        // The facility-wide half (public count, per-component public alerts) at
        // its schema defaults: counts hidden above the threshold, alerts on.
        DB::table('bsf_scarcity_settings')->insertOrIgnore([
            'bsf_verified_id' => $verified->id,
            'updated_by' => null,
        ]);
    }

    /**
     * @return list<array<string, int|string|bool|null>>
     */
    private function rows(int $bsfVerifiedId): array
    {
        $rows = [];

        foreach (self::BLOOD_TYPES as $type) {
            foreach (self::RH_FACTORS as $rhFactor) {
                foreach (self::COMPONENTS as $component) {
                    $rows[] = [
                        'bsf_verified_id' => $bsfVerifiedId,
                        'type' => $type,
                        'rh_factor' => $rhFactor,
                        'component' => $component,
                        'threshold' => 0,
                        'updated_by' => null,
                    ];
                }
            }
        }

        return $rows;
    }
}
