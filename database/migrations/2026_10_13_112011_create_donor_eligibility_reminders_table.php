<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('donor_eligibility_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donor_id')->constrained('donors')->cascadeOnDelete();
            $table->foreignId('donation_timeline_id')->constrained('donation_attempt_timeline')->cascadeOnDelete();
            $table->date('eligible_on');
            $table->dateTime('last_sent_at');
            $table->foreignId('notification_id')->nullable()->constrained('notifications')->nullOnDelete();
            $table->unique(['donor_id', 'donation_timeline_id', 'eligible_on'], 'donor_eligibility_cycle_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('donor_eligibility_reminders');
    }
};
