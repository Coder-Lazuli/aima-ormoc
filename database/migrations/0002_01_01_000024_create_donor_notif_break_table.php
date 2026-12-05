<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donor_operational_notif_break', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('donor_acc_id')->unique()->constrained('donor_accounts');
            $table->dateTime('break_until');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donor_operational_notif_break');
    }
};
