<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bsf_verified', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bsf_id')->unique()->constrained('blood_service_facilities');
            $table->enum('kind', ['BLOOD_BANK', 'BLOOD_STATION']);
            $table->enum('status', ['ACTIVE', 'SUSPENDED', 'DECOMMISSIONED'])->default('ACTIVE');
            // R5.4: off at creation and seeding. Until a facility administrator
            // has reviewed the scarcity thresholds and public settings once and
            // confirmed them, the panel holds them at that page.
            $table->boolean('scarcity_configured')->default(false);
            $table->string('logo_img')->nullable();
            $table->string('slug')->unique();
            $table->foreignId('barangay_id')->constrained('barangays_registered');
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->string('complete_address')->comment('filled from geocoder result');
            $table->json('work_days_and_hrs');
            $table->json('donation_days_and_hrs')->nullable()->comment('nullable for blood stations');
            $table->foreignUuid('created_by')->constrained('app_admin_accounts');
            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('updated_by')->constrained('users');
            $table->timestamp('updated_at')->useCurrent();
            $table->unsignedInteger('version')->default(1)->comment('OCC');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bsf_verified');
    }
};
