<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_drive_timeline', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blood_drive_id')->constrained('blood_drives');
            $table->enum('action', [
                'CREATED',
                'POSTPONED',
                'VENUE_CHANGED',
                'ORG_PARTNERS_UPDATED',
                'BANNER_CHANGED',
                'BSF_INVITED',
                'INVITATION_CANCELLED',
                'INVITED_BSF_ACCEPTED',
                'INVITED_BSF_DECLINED',
                'INVITED_BSF_WITHDRAWN',
                'CANCELLED',
                'CANCELLATION_REVERTED',
            ])->default('CREATED');
            $table->text('description')->comment('system generated');
            $table->timestamp('created_at')->useCurrent();
            $table->foreignUuid('recorded_by')->nullable()->constrained('bsf_staff_accounts')
                ->comment('for ADMINs only; none when the system recorded it (a decommission, R3.1)');
            $table->foreignId('partner_bsf_id')->nullable()->constrained('bsf_verified');

            // The newest entries across drives (the event log).
            $table->index('created_at', 'blood_drive_timeline_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_drive_timeline');
    }
};
