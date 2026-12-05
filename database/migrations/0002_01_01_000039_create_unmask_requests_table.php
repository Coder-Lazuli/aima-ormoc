<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unmask_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('audit_id')->constrained('audits');
            $table->foreignUuid('requested_by')->constrained('app_admin_accounts');
            $table->text('justification');
            $table->timestamp('requested_at')->useCurrent();
            $table->dateTime('expires_at')->comment('15-minute window');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unmask_requests');
    }
};
