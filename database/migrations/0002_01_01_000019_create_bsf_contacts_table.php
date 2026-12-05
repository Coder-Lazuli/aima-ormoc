<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bsf_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bsf_verified_id')->constrained('bsf_verified');
            $table->string('contact')->nullable()->unique()->comment('cannot be updated');
            $table->enum('kind', ['EMAIL', 'PHONE_NUMBER'])->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('otp')->nullable();
            $table->timestamp('otp_expiry')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bsf_contacts');
    }
};
