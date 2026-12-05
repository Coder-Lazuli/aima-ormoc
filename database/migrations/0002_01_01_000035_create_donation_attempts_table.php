<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donation_attempts', function (Blueprint $table) {
            $table->id()->comment('one active attempt per donor is enforced by the unique index below');
            $table->foreignId('donor_id')->constrained('donors');
            $table->foreignId('from_blood_drive_id')->nullable()->constrained('blood_drives')
                ->comment('NULL means the donation happened in the facility & not from drive');
            $table->foreignId('blood_bank_id')->constrained('bsf_verified');
            $table->foreignUuid('request_id')->nullable()
                ->comment('NULL means walk-in');
            $table->foreignId('walkin_intended_bsf_id')->nullable()
                ->comment('NULL means blood_bank_id');
            // Set only with walkin_intended_bsf_id: how the other facility wants the blood kept. Record
            // collection is locked to it. NULL on a type means any (or the donor's own).
            $table->enum('walkin_collection_path', ['PROCESSING', 'QUARANTINED'])->nullable();
            $table->enum('walkin_blood_type', ['A', 'B', 'AB', 'O'])->nullable();
            $table->enum('walkin_rh_factor', ['POSITIVE', 'NEGATIVE'])->nullable();
            // R4.1: a donor aged 16 or 17 has a parent's consent recorded here when the attempt is made. It is
            // never edited: a wrong one is corrected by cancelling the attempt and making a new one.
            $table->boolean('parental_consent')->default(false);

            $table->enum('status', [
                'WAITING_INTERVIEW',
                'WAITING_EXAMINATION',
                'WAITING_CHECKUP',
                'WAITING_INITIAL_SCREENING',
                'WAITING_PHLEBOTOMY',
                'DEFERRED',
                'DONOR_CANCELLED',
                'BLOOD_BANK_CANCELLED',
                'DONATED',
            ])->default('WAITING_INTERVIEW');

            $table->string('interviewed_by')->nullable();
            $table->foreignId('interviewed_by_personnel_id')->nullable()->constrained('facility_personnel');

            $table->string('blood_pressure_mmhg')->nullable();
            $table->decimal('temperature_c', 4, 1)->nullable();
            $table->unsignedInteger('pulse_rate_bpm')->nullable();
            $table->decimal('weight_kg', 5, 2)->nullable();
            $table->string('examined_by')->nullable();
            $table->foreignId('examined_by_personnel_id')->nullable()->constrained('facility_personnel');

            $table->string('checked_up_by')->nullable();
            $table->foreignId('checked_up_by_personnel_id')->nullable()->constrained('facility_personnel');

            $table->enum('blood_type', ['A', 'B', 'AB', 'O'])->nullable();
            $table->enum('rh_factor', ['POSITIVE', 'NEGATIVE'])->nullable();
            $table->string('hemoglobin')->nullable();
            $table->string('screened_by')->nullable();
            $table->foreignId('screened_by_personnel_id')->nullable()->constrained('facility_personnel');

            $table->foreignUuid('collected_blood_id')->nullable()->unique()->constrained('blood_units', 'serial_number');
            $table->string('collected_by')->nullable();
            $table->foreignId('collected_by_personnel_id')->nullable()->constrained('facility_personnel');

            $table->text('outcome_notes')->nullable();
            $table->foreignId('collected_unit_timeline_id')->nullable()->unique();

            $table->timestamp('started_at')->useCurrent()
                ->comment('when the attempt actually began; may be entered after the fact, so this can differ from created_at');
            $table->timestamp('ended_at')->nullable();

            $table->timestamp('created_at')->useCurrent();
            $table->foreignUuid('created_by')->constrained('bsf_staff_accounts');
            $table->timestamp('updated_at')->useCurrent();
            $table->foreignUuid('updated_by')->constrained('bsf_staff_accounts');
            $table->unsignedInteger('version')->default(1)->comment('OCC');

            // A blood bank's donations by status and end: the counts of its list and dashboard.
            $table->index(['blood_bank_id', 'status', 'ended_at'], 'donation_attempts_bank_status_ended_index');

            // R4.1: at most one open attempt per donor. MySQL has no partial index,
            // so a stored column that is the donor id while open and NULL once
            // ended carries the unique key (NULLs never collide).
            if (DB::getDriverName() === 'mysql') {
                $table->unsignedBigInteger('active_key')->nullable()
                    ->storedAs('IF(`ended_at` IS NULL, `donor_id`, NULL)');
                $table->unique('active_key', 'donation_attempts_one_active_per_donor');
            }
        });

        if (DB::getDriverName() !== 'mysql') {
            DB::statement(
                'CREATE UNIQUE INDEX donation_attempts_one_active_per_donor '.
                    'ON donation_attempts (donor_id) WHERE ended_at IS NULL'
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('donation_attempts');
    }
};
