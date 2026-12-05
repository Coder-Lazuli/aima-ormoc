<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // R7.4: what a facility held, as it was when it handed the unit to a courier. A facility's view
        // of a unit it no longer holds is this record and its own timeline, never the unit's live row.
        // One row per hand-off, so a unit that leaves and comes back gives the facility one for each.
        Schema::create('blood_unit_custody_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('blood_id')->constrained('blood_units', 'serial_number');
            $table->foreignId('bsf_verified_id')->constrained('bsf_verified')
                ->comment('the facility that held the unit and let it go');
            $table->timestamp('released_at')->comment('when the unit was handed to the courier');

            $table->uuid('parent_id')->nullable();
            // Whether the unit was an aliquot: all a facility that no longer holds it is shown of how it was made.
            $table->enum('derivation_type', ['COMPONENT_PROCESSING', 'ALIQUOT'])->nullable();
            $table->enum('type', ['A', 'B', 'AB', 'O']);
            $table->enum('rh_factor', ['POSITIVE', 'NEGATIVE']);
            $table->enum('component', ['WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA']);
            $table->enum('anticoagulant', ['CPDA_1', 'CPD', 'ACD']);
            $table->enum('additive_solution', ['SAGM', 'AS_1', 'AS_3', 'AS_5', 'NONE'])->nullable();
            $table->timestamp('collection')->nullable();
            $table->dateTime('expiration');
            $table->unsignedInteger('max_approx_volume_ml');
            $table->unsignedInteger('current_approx_volume_ml');
            $table->integer('min_temp_c')->nullable();
            $table->integer('max_temp_c')->nullable();
            // How the unit was identified when it arrived, kept as the facility held it. Not unique here: a unit that
            // leaves more than once has one snapshot for each.
            $table->string('external_serial_number', 64)->nullable();
            $table->string('external_din', 64)->nullable();
            $table->string('external_product_code', 32)->nullable();
            $table->foreignId('source_bsf_id')->constrained('blood_service_facilities');
            $table->string('status', 32)->comment('the status the unit had in this facility just before it was handed over');

            // The screening result as it stood: the facility recorded it while it held the unit.
            $table->boolean('malaria')->nullable();
            $table->boolean('syphilis_tpha')->nullable();
            $table->boolean('hbsag')->nullable();
            $table->boolean('hiv_ag_ab')->nullable();
            $table->boolean('anti_hcv')->nullable();
            $table->string('final_screened_by')->nullable();
            $table->timestamp('final_screened_at')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['bsf_verified_id', 'blood_id'], 'blood_unit_custody_snapshots_facility_unit_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_unit_custody_snapshots');
    }
};
