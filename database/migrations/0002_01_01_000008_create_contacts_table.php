<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->string('contact')->nullable()->unique()->comment('cannot be updated');
            $table->enum('kind', ['EMAIL', 'PHONE_NUMBER']);
            $table->string('claim_otp')->nullable()
                ->comment('for verifying contact ownership during admin/staff registration or user adding contact themselves');
            $table->timestamp('claim_otp_expiry')->nullable()
                ->comment('server can only send another otp after this expires');
            $table->foreignId('claiming_user_id')->nullable()->constrained('users')
                ->comment('nullable when this contact has never been claimed by any user (donor-only claims are tracked separately)');
            $table->timestamp('user_claimed_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedInteger('otp_resend_count')->default(0)
                ->comment('resets after another user claims contact; flag if unverified user loses claim to contact');
            $table->unsignedInteger('failed_attempts')->default(0)->comment('for user guessing the otp');
            $table->boolean('notify')->default(true)->comment('automatic turn to 1 once agreed to terms and conditions');
            $table->timestamp('created_at')->useCurrent();
        });

        // future suggestion: tackling contact recycling through monthly optional otp
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
