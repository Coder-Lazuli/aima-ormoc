<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R1.17 / R1.21: the single-use password reset link, which lets a person choose a
 * first password or reset a forgotten one without anyone else ever knowing it. Only the
 * SHA-256 of the token is stored; the token itself exists only in the link. A mobile number gets a 6-digit code instead,
 * for the person's own forgot-password request: only its hash is stored, and the row's token_hash is then a random
 * value that no link carries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('contact_id')->constrained('contacts')
                ->comment('the contact the link was sent to; must still be claimed by user_id when the link is used');
            $table->char('token_hash', 64)->unique()->comment('SHA-256 of the token; the token itself is never stored');
            $table->string('code_hash')->nullable()->comment('hash of the 6-digit code sent to a mobile number; NULL for a link');
            $table->unsignedInteger('failed_attempts')->default(0)->comment('wrong guesses at the code; the code dies at the limit');
            $table->dateTime('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')
                ->comment('staff member who sent it; NULL for self-service and system');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_tokens');
    }
};
