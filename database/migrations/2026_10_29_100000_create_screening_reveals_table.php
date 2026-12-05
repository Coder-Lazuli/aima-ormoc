<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // R4.2.4, B76: an administrator of the recording bank revealed a donation's screening markers, for 15 minutes.
        // Immutable once created, like unmask_requests (R7.3). The entry on the attempt's timeline records it for the log.
        Schema::create('screening_reveals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donation_attempt_id')->constrained('donation_attempts');
            $table->foreignUuid('revealed_by')->constrained('bsf_staff_accounts');
            $table->text('reason');
            $table->timestamp('requested_at')->useCurrent();
            $table->dateTime('expires_at')->comment('15-minute window');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('screening_reveals');
    }
};
