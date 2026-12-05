<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donor_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->unique()->constrained('users');
            $table->enum('active_status', ['ACTIVE', 'DEACTIVATED', 'SUSPENDED'])->default('ACTIVE');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('created_at')->useCurrent();
            $table->foreignId('updated_by')->constrained('users');
            $table->timestamp('updated_at')->useCurrent();
            $table->unsignedInteger('version')->default(1)->comment('OCC; self deactivation vs admin suspension race');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donor_accounts');
    }
};
