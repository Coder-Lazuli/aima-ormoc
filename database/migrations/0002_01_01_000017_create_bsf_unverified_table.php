<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bsf_unverified', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bsf_id')->unique()->constrained('blood_service_facilities');
            $table->foreignId('created_by')->constrained('users');
            // R3.2: the verified facility whose staff registered it. Only that
            // facility's staff may correct its name (and only while no other
            // facility refers to it); anything else is the app administrator's.
            // The foreign key is added with the deferred ones.
            $table->unsignedBigInteger('created_by_bsf_verified_id')->nullable();

            // R3.2: set when an app administrator verifies it. The facility
            // that was verified is a new one; this row is frozen and the
            // records that refer to it keep doing so, as if it had not been.
            // The foreign key is added with the deferred ones.
            $table->unsignedBigInteger('promoted_to_bsf_verified_id')->nullable();
            $table->timestamp('promoted_at')->nullable();
            $table->foreignId('promoted_by')->nullable()->constrained('users');
            $table->timestamp('created_at')->useCurrent();
        });

        // for recorded BSF without system access; cannot be updated only removed
    }

    public function down(): void
    {
        Schema::dropIfExists('bsf_unverified');
    }
};
