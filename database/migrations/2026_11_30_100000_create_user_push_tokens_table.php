<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // R6.1: where to push for a donor's phone. One token per trusted device; a token belongs to one phone, so it is unique.
        Schema::create('user_push_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('device_id')->comment('the trusted device (user_trusted_devices.device_id) the token was sent from');
            $table->string('token', 512)->comment('the push service\'s address for the phone; replaced when the phone sends a new one');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();

            $table->unique(['user_id', 'device_id']);
            $table->unique('token');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_push_tokens');
    }
};
