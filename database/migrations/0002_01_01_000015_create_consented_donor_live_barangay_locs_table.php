<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consented_donor_live_barangay_locs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('consented_donor_acc_id');
            $table->unique('consented_donor_acc_id', 'consented_donor_live_barangay_locs_acc_unique');
            $table->foreign('consented_donor_acc_id', 'consented_donor_live_barangay_locs_acc_foreign')
                ->references('id')->on('consented_livetracking_donor_accs')
                ->cascadeOnDelete();
            $table->foreignId('live_barangay_id')->constrained('barangays_registered');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
        });

        // remove from record if they withdrew consent; it stores only the snapped barangay; raw coordinates are never persisted (R2.8).
    }

    public function down(): void
    {
        Schema::dropIfExists('consented_donor_live_barangay_locs');
    }
};
