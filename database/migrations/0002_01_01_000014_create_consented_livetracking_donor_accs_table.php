<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consented_livetracking_donor_accs', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('donor_acc_id')->unique()->constrained('donor_accounts');
            $table->timestamp('consented_at')->useCurrent();
        });

        // delete upon consent withdrawal
    }

    public function down(): void
    {
        Schema::dropIfExists('consented_livetracking_donor_accs');
    }
};
