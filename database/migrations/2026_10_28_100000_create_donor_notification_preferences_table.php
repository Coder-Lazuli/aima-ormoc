<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only opt-outs are stored: a group with no row is on.
        Schema::create('donor_notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('donor_acc_id')->constrained('donor_accounts');
            $table->enum('group', ['ELIGIBILITY', 'BLOOD_REQUESTS', 'DRIVE_ANNOUNCEMENTS', 'DRIVE_CHANGES']);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['donor_acc_id', 'group']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donor_notification_preferences');
    }
};
