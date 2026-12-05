<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donation_attempt_timeline', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donation_attempt_id')->constrained('donation_attempts');

            $table->enum('action', [
                'APPLIED',
                'CHANGE_TO_WALK_IN',
                'CHANGE_TO_REQUESTED',
                'REQUEST_CHANGED',
                'PASSED_INTERVIEW',
                'PASSED_PHYSICAL_EXAMINATION',
                'PASSED_CHECKUP',
                'PASSED_INITIAL_SCREENING',
                'DONATED',
                'DEFERRED',
                'DEFERRAL_LIFTED',
                'DONOR_CANCELLED',
                'BLOOD_BANK_CANCELLED',
                'SCREENING_REVEALED',
                'STAGE_CORRECTED',
                'SCREENING_RESULT_RECORDED',
            ])->default('APPLIED');
            $table->text('description')->comment('system generated');
            $table->json('details')->nullable();
            $table->timestamp('deferral_timeline_voided_at')->nullable();
            $table->foreignUuid('deferral_timeline_voided_by')->nullable()
                ->comment('must be ADMINISTRATOR');
            $table->text('deferral_lift_reason')->nullable();

            // Null for a system entry: a block ended the attempt (R2.2).
            $table->foreignUuid('recorded_by')->nullable()->constrained('bsf_staff_accounts');
            $table->timestamp('occured_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();

            // The newest entries across attempts (the event log).
            $table->index('occured_at', 'donation_attempt_timeline_occured_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donation_attempt_timeline');
    }
};
