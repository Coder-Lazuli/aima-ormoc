<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_unit_timeline', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('blood_id')->constrained('blood_units', 'serial_number');
            $table->foreignUuid('request_id')->nullable();
            $table->foreignId('request_unit_id')->nullable();
            // R4.2.5: the patient a crossmatch result is about (required on a PASSED/FAILED_CROSSMATCHING row); the request above is only the
            // one it was recorded against. Cleared when the patient is deleted. The key is added with the other deferred ones.
            $table->unsignedBigInteger('patient_id')->nullable();
            // R4.2.10: the batch the entry is about (added, removed, moved, handed over, received, rejected, returned).
            // The key is added by the batches' create-table migration.
            $table->uuid('batch_id')->nullable();
            $table->enum('action', [
                'ADDED',
                'COLLECTED',
                'PROCESSED_TO_COMPONENT',
                'PROCESSED_FROM_WHOLE_BLOOD',
                'PASSED_SCREENING',
                'FAILED_SCREENING',
                'STORED',
                'ALIQUOTED_FROM_PARENT',
                'ALIQUOTED',
                'PASSED_CROSSMATCHING',
                'FAILED_CROSSMATCHING',
                'ISSUED',
                'RETURNED_UNOPENED',
                'RESERVED',
                'RESERVATION_CLEARED',
                'EXPIRED',
                'DISCARDED',
                'TRANSFERRED',
                'MOVED',
            ])->default('COLLECTED');
            $table->foreignUuid('recorded_by')->nullable()->constrained('bsf_staff_accounts');
            $table->foreignId('bsf_verified_id_at_time')->constrained('bsf_verified')
                ->comment('facility that held custody when this row was recorded — set from blood_units.kept_by_verified_bsf at insert time, never modified afterward');
            $table->text('description')->comment('system-generated summary of the event');
            $table->text('notes')->nullable()->comment('user/staff-provided rationale, when applicable');
            $table->timestamp('voided_at')->nullable();
            $table->foreignUuid('voided_by')->nullable()->constrained('bsf_staff_accounts');
            $table->timestamp('occured_at')->useCurrent()
                ->comment('may not always be the same time as when the user records it');
            $table->timestamp('created_at')->useCurrent();

            // The Our Units list reads each unit's latest event this facility holds a window for.
            $table->index(['blood_id', 'bsf_verified_id_at_time', 'occured_at'], 'blood_unit_timeline_unit_facility_time_index');
            // A facility's newest entries across all its units (the event log).
            $table->index(['bsf_verified_id_at_time', 'occured_at'], 'blood_unit_timeline_facility_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_unit_timeline');
    }
};
