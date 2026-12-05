<?php

namespace Database\Seeders;

use App\Support\BarangayReference;
use Illuminate\Database\Seeder;

/**
 * R2.8: the registered-location tables hold only places actually in use. The
 * initial seed is Ormoc City, Leyte only (from barangays.json); anything else
 * is added on demand.
 */
class GeographySeeder extends Seeder
{
    public function run(): void
    {
        BarangayReference::registerCity('Leyte', 'Ormoc City');
    }
}
