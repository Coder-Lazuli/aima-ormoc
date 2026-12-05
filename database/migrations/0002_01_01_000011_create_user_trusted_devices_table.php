<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_trusted_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('device_id')->comment('client-generated UUID, stored persistently on device/browser');
            $table->enum('platform', ['WEB', 'ANDROID', 'IOS']);
            $table->string('label')->nullable()->comment('e.g. "Chrome on Windows", "iPhone 14" - for user-facing device list');
            $table->dateTime('trusted_at')->comment('when this device last passed OTP');
            $table->timestamp('last_logged_in_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['user_id', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_trusted_devices');
    }
};
