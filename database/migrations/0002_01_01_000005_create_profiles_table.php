<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->string('profile_img')->nullable();
            // (100 + 100 + 100 + 20) characters × 4 bytes = 1,280 bytes, which comfortably drops below the 3,072-byte index threshold.
            $table->string('last_name', 255)->nullable();
            $table->string('first_name', 255)->nullable();
            $table->string('middle_name', 100)->nullable();
            $table->string('suffix', 20)->nullable();
            $table->enum('sex', ['MALE', 'FEMALE']);
            $table->date('birthdate')->nullable();
            $table->foreignId('barangay_id')->constrained('barangays_registered');

            // in line with Data Privacy Act of 2012
            $table->enum('block_status', ['ACTIVE', 'BLOCKED'])->default('ACTIVE');
            $table->timestamp('block_requested_at')->nullable();
            // blocked_by references app_admin_accounts, created later.
            // Column added here nullable, FK constraint added in the deferred-foreign-keys migration.
            $table->uuid('blocked_by')->nullable();

            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();

            $table->unsignedInteger('version')->default(1)->comment('OCC');

            $table->unique(
                ['last_name', 'first_name', 'middle_name', 'suffix', 'sex', 'birthdate'],
                'profiles_identity_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
