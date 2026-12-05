<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_audience', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('notification_id')->constrained('notifications')
                ->cascadeOnDelete()
                ->comment('e.g., one notif for all staff of a bsf');
            $table->enum('role', [
                'APP_ADMINISTRATOR',
                'BLOOD_BANK_ADMINISTRATOR',
                'BLOOD_BANK_STAFF',
                'BLOOD_STATION_ADMINISTRATOR',
                'BLOOD_STATION_STAFF',
                'DONOR',
                'ALL',
            ])->comment('some notifications only for when user log in as donor for example');
            $table->boolean('read')->default(false);
            // R6.3: a donor's Delete hides the notice from their inbox, on the web and in the app. The receipt stays, since the
            // eligibility reminder's quiet period reads the latest notice a donor received. A staff member's Delete removes the row.
            $table->timestamp('dismissed_at')->nullable();

            // R6.1: one audience row per (notification, recipient). Read state is
            // inherently per-recipient, so a repeat row for the same pair would be
            // a duplicate, not a second delivery.
            $table->unique(['notification_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_audience');
    }
};
