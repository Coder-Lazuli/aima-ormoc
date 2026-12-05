<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // This table was removed from the latest schema: organization partners are now a JSON field on blood_drives.
        Schema::dropIfExists('blood_drive_organization_partners');
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_drive_organization_partners');
    }
};
