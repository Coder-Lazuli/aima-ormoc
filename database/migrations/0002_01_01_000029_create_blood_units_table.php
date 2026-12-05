<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_units', function (Blueprint $table) {
            $table->uuid('serial_number')->primary();
            // R4.2.9: a unit from outside carries one of two kinds of number.
            // A plain serial number is unique on its own. An ISBT 128 label
            // carries the donation number (DIN) and
            // the product code as two barcodes. Components made from one
            // donation share the DIN and differ only in the product code, so
            // the pair is what is unique, never the DIN alone.
            $table->string('external_serial_number', 64)->nullable()->unique()
                ->comment("the unit's own serial number when it came with a plain one rather than a DIN and product code");
            $table->string('external_din', 64)->nullable()
                ->comment("the DIN printed on the unit's own ISBT 128 label, when it arrived with one");
            $table->string('external_product_code', 32)->nullable()
                ->comment('the product code from the same label; shared DINs differ only here');
            $table->unique(['external_din', 'external_product_code']);
            $table->enum('type', ['A', 'B', 'AB', 'O']);
            $table->enum('rh_factor', ['POSITIVE', 'NEGATIVE']);
            $table->enum('component', ['WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA'])
                ->default('WHOLE_BLOOD');
            $table->enum('anticoagulant', ['CPDA_1', 'CPD', 'ACD']);
            $table->enum('additive_solution', ['SAGM', 'AS_1', 'AS_3', 'AS_5', 'NONE'])->nullable()
                ->comment('packed RBC only: the solution the red cells are kept in, NONE when there is none; empty for every other component');

            $table->boolean('malaria')->nullable();
            $table->boolean('syphilis_tpha')->nullable();
            $table->boolean('hbsag')->nullable();
            $table->boolean('hiv_ag_ab')->nullable();
            $table->boolean('anti_hcv')->nullable();
            $table->string('final_screened_by')->nullable();
            $table->timestamp('final_screened_at')->nullable();
            $table->timestamp('collection')->useCurrent();
            $table->dateTime('expiration');
            $table->unsignedInteger('max_approx_volume_ml');
            $table->unsignedInteger('current_approx_volume_ml');
            $table->integer('min_temp_c');
            $table->integer('max_temp_c');
            $table->foreignId('donor_id')->nullable()->constrained('donors');
            $table->enum('status', [
                'PROCESSING',
                'PROCESSED_TO_COMPONENT',
                'QUARANTINED',
                'STORED',
                'ISSUED',
                'ISSUED_UNRETURNED',
                'TO_DISCARD',
                'DISCARDED',
                'IN_TRANSIT',
                'TRANSFERRED_OUT_OF_SYS',
            ]);

            $table->uuid('root_id')
                ->comment('the original collected whole blood unit this one traces back to; self-referencing (root points to itself) for units with no parent');
            $table->enum('derivation_type', ['COMPONENT_PROCESSING', 'ALIQUOT'])->nullable();
            $table->uuid('parent_id')->nullable();
            $table->foreignId('source_bsf_id')->constrained('blood_service_facilities')
                ->comment("source bsf before it's added to the system.");
            $table->foreignId('kept_by_verified_bsf')->constrained('bsf_verified');

            // R4.2.10: the batch the unit is in, which holds the target and the receiving facility; being in one is the
            // unit's reservation, and it persists through IN_TRANSIT until receipt is confirmed. The key is added by the
            // batches' create-table migration, since they are created after this table.
            $table->uuid('batch_id')->nullable()
                ->comment('the batch this unit is in, NULL when in none; the batch holds the target and the receiving facility');

            $table->foreignUuid('request_id')->nullable()
                ->comment('request_id NOT NULL AND request_unit_id NULL means status = PROCESSING');

            $table->foreignId('request_unit_id')->nullable()->unique()
                ->comment('the request slot this unit is linked to; NULL when it is in none');

            $table->foreignUuid('added_by')->constrained('bsf_staff_accounts');
            $table->timestamp('added_at')->useCurrent();
            $table->foreignUuid('updated_by')->constrained('bsf_staff_accounts');
            $table->timestamp('updated_at')->useCurrent();

            $table->unsignedInteger('version')->default(1)->comment('OCC');

            // R4.2.8: the expiry sweep selects by status and expiration.
            $table->index(['status', 'expiration'], 'blood_units_status_expiration_index');
            // The facility's own units by status and expiry: the counts of its lists and dashboard.
            $table->index(['kept_by_verified_bsf', 'status', 'expiration'], 'blood_units_custodian_status_expiration_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_units');
    }
};
