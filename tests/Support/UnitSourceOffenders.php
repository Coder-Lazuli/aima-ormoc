<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * What a seeded database must satisfy about where its units came from: every unit's source facility is a verified blood
 * bank (OSPA or PRC in the pilot), the facility that collected the blood or supplied it. This is the seeders' rule, not
 * the app's: Add external unit still lets staff name any facility, verified or not, as the source (R4.2.9). Shared by the
 * development and the UAT seeding tests.
 */
final class UnitSourceOffenders
{
    /** @return list<string> every unit whose source is not a verified blood bank, one line each */
    public static function find(): array
    {
        $sql = "select u.serial_number, u.source_bsf_id, (select concat(f.display_name, ' (', coalesce(v.kind, 'not verified'), ')') from blood_service_facilities f left join bsf_verified v on v.bsf_id = f.id where f.id = u.source_bsf_id limit 1) as source "
            .'from blood_units u '
            ."where not exists (select 1 from bsf_verified v where v.bsf_id = u.source_bsf_id and v.kind = 'BLOOD_BANK') "
            .'order by u.serial_number';

        return array_map(
            fn (object $row): string => "blood unit {$row->serial_number}: its source facility ".($row->source ?? "#{$row->source_bsf_id} (not a verified facility)").' is not a blood bank',
            DB::select($sql),
        );
    }
}
