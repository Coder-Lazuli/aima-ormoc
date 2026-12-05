<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_drive_bsf_partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blood_drive_id')->constrained('blood_drives');
            $table->foreignId('partner_bsf_id')->constrained('bsf_verified');
            $table->timestamp('invited_at')->useCurrent();
            $table->timestamp('accepted_at')->nullable()->comment('declined and withdrawn invitations are removed from the table');
            $table->unique(['blood_drive_id', 'partner_bsf_id'], 'blood_drive_bsf_partners_index_5');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_drive_bsf_partners');
    }
};
