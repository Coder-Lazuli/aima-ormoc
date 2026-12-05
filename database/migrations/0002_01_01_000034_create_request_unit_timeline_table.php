<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_unit_timeline', function (Blueprint $table) {
            $table->id();
            // B68: every entry belongs to a request; a null slot is an event of the request itself (published,
            // emergency flag, patient details corrected).
            $table->foreignUuid('blood_request_id')->constrained('blood_requests');
            $table->foreignId('request_unit_id')->nullable()->constrained('blood_request_units');
            $table->enum('action', [
                'REQUEST_MADE',
                'SCREENING_UNIT',
                'MARKED_READY_FOR_PICKUP',
                'SENT_FOR_TRANSIT',
                'MARKED_ON_SITE',
                'ISSUED',
                'SENDER_CANCELLED',
                'REQUESTER_CANCELLED',
                'DONOR_FAILED',
                'UNIT_REJECTED',
                'REQUESTER_DECLINED',
                'PUBLISHED',
                'EMERGENCY_MARKED',
                'EMERGENCY_CLEARED',
                'PATIENT_CORRECTED',
                'BLOOD_TYPE_CHANGED',
            ])->default('REQUEST_MADE');
            // Null for a system-triggered row (a linked unit expiring, R4.2.8), as on blood_unit_timeline.
            $table->foreignUuid('recorded_by')->nullable()->constrained('bsf_staff_accounts');
            $table->text('description');
            $table->text('notes')->nullable();
            $table->timestamp('occured_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();

            // The newest entries across requests (the event log).
            $table->index('occured_at', 'request_unit_timeline_occured_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_unit_timeline');
    }
};
