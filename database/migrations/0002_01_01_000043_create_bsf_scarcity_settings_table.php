<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // R5.4: the facility-wide half of the scarcity configuration, one row per
        // verified facility, provisioned with the thresholds (R3.1). Kept off
        // bsf_verified so a staff administrator's display setting does not pass
        // through that row's app-administrator audit and version handling.
        Schema::create('bsf_scarcity_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bsf_verified_id')->unique()->constrained('bsf_verified');
            $table->boolean('is_quantity_public_view')->default(false)
                ->comment('show the exact count above the threshold; at or below it the count is always shown');
            // One flag per component, not per blood type: carrying a component is a
            // property of the facility's equipment. Off means the public tier never
            // raises a scarcity alert for it. Blood banks must keep all four on.
            $table->boolean('public_alerts_whole_blood')->default(true);
            $table->boolean('public_alerts_packed_rbc')->default(true);
            $table->boolean('public_alerts_platelets')->default(true);
            $table->boolean('public_alerts_fresh_frozen_plasma')->default(true);
            $table->foreignUuid('updated_by')->nullable()->constrained('bsf_staff_accounts');
            $table->timestamp('updated_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bsf_scarcity_settings');
    }
};
