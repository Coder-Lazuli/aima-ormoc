<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * This migration wires up the handful of foreign keys that couldn't be
 * declared inline because they form dependency cycles between tables:
 *
 *   - profiles.blocked_by          -> app_admin_accounts.id
 *   - app_admin_accounts.created_by -> app_admin_accounts.id (self)
 *   - app_admin_accounts.updated_by -> app_admin_accounts.id (self)
 *   - blood_units.root_id              -> blood_units.serial_number (self)
 *   - blood_units.parent_id           -> blood_units.serial_number (self)
 *
 * The blood_drives / blood_drive_bsf_partners / blood_drive_timeline
 * foreign keys are deliberately absent: those columns are declared inline via
 * ->constrained() in their own create-table migrations, so re-attaching them
 * here would fail with a duplicate constraint name.
 *
 * All of these tables/columns already exist by this point in the migration
 * order, so the constraints can be safely attached here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->foreign('blocked_by')->references('id')->on('app_admin_accounts');
        });

        Schema::table('app_admin_accounts', function (Blueprint $table) {
            $table->foreign('created_by')->references('id')->on('app_admin_accounts');
            $table->foreign('updated_by')->references('id')->on('app_admin_accounts');
        });

        Schema::table('blood_units', function (Blueprint $table) {
            $table->foreign('root_id')->references('serial_number')->on('blood_units');
            $table->foreign('parent_id')->references('serial_number')->on('blood_units');
            $table->foreign('request_id')->references('id')->on('blood_requests');
            $table->foreign('request_unit_id')->references('id')->on('blood_request_units');
        });

        Schema::table('blood_requests', function (Blueprint $table) {
            $table->foreign('physician_personnel_id')->references('id')->on('facility_personnel');
            $table->foreign('patient_id')->references('id')->on('patients');
        });

        Schema::table('donors', function (Blueprint $table) {
            $table->foreign('deferral_source_attempt_id')->references('id')->on('donation_attempts');
        });

        Schema::table('bsf_unverified', function (Blueprint $table) {
            $table->foreign('created_by_bsf_verified_id')->references('id')->on('bsf_verified');
            $table->foreign('promoted_to_bsf_verified_id')->references('id')->on('bsf_verified');
        });

        Schema::table('donation_attempts', function (Blueprint $table) {
            $table->foreign('request_id')->references('id')->on('blood_requests');
            $table->foreign('walkin_intended_bsf_id')->references('id')->on('blood_service_facilities');
            $table->foreign('collected_unit_timeline_id')->references('id')->on('blood_unit_timeline');
        });

        Schema::table('donation_attempt_timeline', function (Blueprint $table) {
            $table->foreign('deferral_timeline_voided_by')->references('id')->on('bsf_staff_accounts');
        });

        Schema::table('blood_unit_timeline', function (Blueprint $table) {
            $table->foreign('request_id')->references('id')->on('blood_requests');
            $table->foreign('request_unit_id')->references('id')->on('blood_request_units');
            $table->foreign('patient_id')->references('id')->on('patients')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropForeign(['blocked_by']);
        });

        Schema::table('app_admin_accounts', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
            $table->dropForeign(['updated_by']);
        });

        Schema::table('blood_units', function (Blueprint $table) {
            $table->dropForeign(['root_id']);
            $table->dropForeign(['parent_id']);
            $table->dropForeign(['request_id']);
            $table->dropForeign(['request_unit_id']);
        });

        Schema::table('blood_unit_timeline', function (Blueprint $table) {
            $table->dropForeign(['request_id']);
            $table->dropForeign(['request_unit_id']);
            $table->dropForeign(['patient_id']);
        });

        Schema::table('blood_requests', function (Blueprint $table) {
            $table->dropForeign(['physician_personnel_id']);
            $table->dropForeign(['patient_id']);
        });

        Schema::table('donors', function (Blueprint $table) {
            $table->dropForeign(['deferral_source_attempt_id']);
        });

        Schema::table('bsf_unverified', function (Blueprint $table) {
            $table->dropForeign(['created_by_bsf_verified_id']);
            $table->dropForeign(['promoted_to_bsf_verified_id']);
        });

        Schema::table('donation_attempts', function (Blueprint $table) {
            $table->dropForeign(['request_id']);
            $table->dropForeign(['walkin_intended_bsf_id']);
            $table->dropForeign(['collected_unit_timeline_id']);
        });

        Schema::table('donation_attempt_timeline', function (Blueprint $table) {
            $table->dropForeign(['deferral_timeline_voided_by']);
        });
    }
};
