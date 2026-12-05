<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->unique()->constrained('profiles');
            $table->text('password');
            $table->boolean('require_pw_change')->default(true)
                ->comment('after user logging in for the first time');
            // R1.17: true until the owner sets a password from the activation link.
            $table->boolean('activation_pending')->default(false)
                ->comment('true until the owner sets a password from the activation link; the stored password is a random unusable hash until then');
            $table->string('remember_token')->nullable();
            $table->enum('status', ['UNVERIFIED', 'VERIFIED'])->default('UNVERIFIED');
            $table->boolean('termsconditions_consented')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
