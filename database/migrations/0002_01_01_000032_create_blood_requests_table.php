<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('is_emergency')->default(false);
            $table->enum('status', ['PENDING', 'UNITS_ASSIGNED', 'UNITS_ON_SITE', 'DONE', 'CANCELLED'])->default('PENDING');
            $table->string('patient_name')->nullable()
                ->comment('first, middle and last name as typed; cleared 10 years after the request is last updated');
            $table->unsignedBigInteger('patient_id')->nullable()
                ->comment('the patient on the facility patient list; NULL for a paper request, whose patient is only typed, and once the name is cleared');
            $table->string('physician')->nullable()
                ->comment('who ordered it; required when a request is made, and cleared with the patient name after 10 years');
            $table->unsignedBigInteger('physician_personnel_id')->nullable()
                ->comment('the person on the facility personnel list; NULL for a paper request, whose physician is only typed here');

            $table->enum('blood_type', ['A', 'B', 'AB', 'O']);
            $table->enum('rh_factor', ['POSITIVE', 'NEGATIVE']);
            $table->timestamp('published_at')->nullable()
                ->comment('can only publish if status = PENDING');
            $table->foreignUuid('published_by')->nullable()->constrained('bsf_staff_accounts');
            $table->foreignId('from_unverified_bsf_id')->nullable()->constrained('bsf_unverified')
                ->comment('NOT NULL means unverified BSF request');
            $table->foreignId('from_verified_bsf_id')->constrained('bsf_verified');
            $table->foreignUuid('requested_by')->constrained('bsf_staff_accounts');
            $table->timestamp('requested_at')->useCurrent();
            $table->foreignUuid('updated_by')->constrained('bsf_staff_accounts');
            $table->timestamp('updated_at')->useCurrent();

            $table->unsignedInteger('version')->default(1)->comment('OCC');

            // A facility's requests by status and emergency: the counts of its lists and dashboard.
            $table->index(['from_verified_bsf_id', 'status', 'is_emergency'], 'blood_requests_facility_status_emergency_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_requests');
    }
};
