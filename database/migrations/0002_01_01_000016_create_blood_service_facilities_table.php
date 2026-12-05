<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_service_facilities', function (Blueprint $table) {
            $table->id();
            // R3.2: one name space for verified and unverified facilities alike.
            // The two keys are the names with case, accents, punctuation and
            // spacing ignored, and they carry the uniqueness, not the names
            // themselves: an unverified facility that has since been verified
            // is frozen, keeps its name for the records that refer to it, and
            // releases its keys so the verified facility can take the name.
            $table->string('full_name');
            $table->string('display_name');
            $table->string('name_key')->nullable()->unique();
            $table->string('full_name_key')->nullable()->unique();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('updated_by')->constrained('users');
            $table->timestamp('updated_at')->useCurrent();
            $table->unsignedInteger('version')->default(1)->comment('OCC');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_service_facilities');
    }
};
