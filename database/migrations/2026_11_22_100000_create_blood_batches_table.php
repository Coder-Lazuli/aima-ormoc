<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // R4.2.10, B149: units going to another facility move in batches. A batch has one sender and one target, a facility's
        // stock or a blood request; the unit holds the batch's id (blood_units.batch_id) and the batch holds the target.
        // A facility may have several batches for the same target. Whether a batch is waiting for screening or ready for
        // pickup is worked out from its units, never stored.
        Schema::create('blood_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('from_verified_bsf_id')->constrained('bsf_verified')
                ->comment('the sender: the facility that holds the units while the batch is open or in transit');
            $table->enum('target_kind', ['FACILITY', 'REQUEST'])
                ->comment('FACILITY: set aside for the facility\'s stock; REQUEST: for a blood request, one slot each');
            $table->foreignId('destination_bsf_id')->constrained('blood_service_facilities')
                ->comment('the receiving facility (verified or unverified); for a REQUEST target, the one that made the request');
            $table->foreignUuid('request_id')->nullable()->constrained('blood_requests')
                ->comment('REQUEST target only');
            $table->enum('status', ['OPEN', 'IN_TRANSIT', 'CLOSED', 'CANCELLED'])->default('OPEN')
                ->comment('OPEN: before the courier; CLOSED: every unit received, returned or rejected, or handed outside the network; CANCELLED: emptied before dispatch');

            $table->foreignUuid('created_by')->constrained('bsf_staff_accounts');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('dispatched_at')->nullable()->comment('when the courier took it; the sender cannot change the batch after');
            $table->foreignUuid('dispatched_by')->nullable()->constrained('bsf_staff_accounts');
            $table->timestamp('closed_at')->nullable();
            $table->foreignUuid('updated_by')->constrained('bsf_staff_accounts');
            $table->timestamp('updated_at')->useCurrent();
            $table->unsignedInteger('version')->default(1)->comment('OCC');

            // A sender's batches by state (Outbound batches), and a receiver's (Inbound batches).
            $table->index(['from_verified_bsf_id', 'status'], 'blood_batches_sender_status_index');
            $table->index(['destination_bsf_id', 'status'], 'blood_batches_destination_status_index');
            $table->index('request_id', 'blood_batches_request_index');
        });

        DB::statement("ALTER TABLE blood_batches ADD CONSTRAINT blood_batches_target_check CHECK ((target_kind = 'REQUEST') = (request_id IS NOT NULL))");

        // The units point at their batch; the column is in the create-table migrations of blood_units and
        // blood_unit_timeline, and the key is added here because the batches are created after them.
        Schema::table('blood_units', function (Blueprint $table) {
            $table->foreign('batch_id')->references('id')->on('blood_batches');
        });

        Schema::table('blood_unit_timeline', function (Blueprint $table) {
            $table->foreign('batch_id')->references('id')->on('blood_batches');
        });
    }

    public function down(): void
    {
        Schema::table('blood_unit_timeline', function (Blueprint $table) {
            $table->dropForeign(['batch_id']);
        });

        Schema::table('blood_units', function (Blueprint $table) {
            $table->dropForeign(['batch_id']);
        });

        Schema::dropIfExists('blood_batches');
    }
};
