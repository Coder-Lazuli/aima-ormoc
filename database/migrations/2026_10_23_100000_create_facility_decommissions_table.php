<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // R3.1: one row per decommission of a verified facility, kept after it finishes. It says where the run is,
        // what it has done so far and why it stopped, so a stopped run is carried on from there and never started
        // over or rolled back.
        Schema::create('facility_decommissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bsf_verified_id')->constrained('bsf_verified');
            $table->foreignUuid('started_by')->constrained('app_admin_accounts');
            $table->enum('status', ['RUNNING', 'FAILED', 'COMPLETED'])->default('RUNNING');
            $table->string('step', 32)->nullable()->comment('the step the run is on, or stopped at');
            $table->json('totals')->nullable()->comment('what each step has settled so far');
            $table->text('last_error')->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();

            // A facility has at most one run that is not finished (running, or stopped and waiting to be resumed).
            // A facility reinstated and decommissioned again gets a new row once the earlier one is completed.
            $table->unsignedBigInteger('unfinished_for_bsf_verified_id')->nullable()
                ->virtualAs("CASE WHEN status IN ('RUNNING', 'FAILED') THEN bsf_verified_id END")
                ->unique('facility_decommissions_one_unfinished_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('facility_decommissions');
    }
};
