<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * What every installation needs, in every environment, and nothing else: the reference data, the barangays of Ormoc City
     * and the first app administrator (APP_ADMIN_*). Facilities are added by that administrator in the app.
     */
    public function run(): void
    {
        $this->call(AuditActionTypeSeeder::class);
        $this->call(NotificationTypeSeeder::class);
        $this->call(GeographySeeder::class);
        $this->call(AppAdminSeeder::class);
    }
}
