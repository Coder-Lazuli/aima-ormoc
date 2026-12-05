<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_admin_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->unique()->constrained('users');
            $table->boolean('suspended')->default(false);

            // Self-referencing FKs: column added here, constraint added in the
            // deferred-foreign-keys migration once the table fully exists.
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->uuid('updated_by')->nullable()
                ->comment('logically not-null; nullable here only to break the self-reference cycle at creation time');
            $table->timestamp('updated_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_admin_accounts');
    }
};
