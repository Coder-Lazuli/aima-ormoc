<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique()
                ->comment('BLOOD_REQUEST_MATCH, DEVICE_TRUSTED, DRIVE_REMINDER, etc.');
            $table->enum('category', ['SECURITY', 'OPERATIONAL']);
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('type')->constrained('notification_types');
            $table->json('notification');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('notification_types');
    }
};
