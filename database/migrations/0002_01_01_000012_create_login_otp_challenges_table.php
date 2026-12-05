<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_otp_challenges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('contact_id')->constrained('contacts')->comment('verified contact the code was sent to');
            $table->string('device_id');
            $table->string('otp');
            $table->dateTime('otp_expiry');
            $table->unsignedInteger('resend_count')->default(0);
            $table->unsignedInteger('failed_attempts')->default(0)->comment('for user guessing the otp');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('resolved_at')->nullable();
        });

        // Partial unique index (not expressible via Blueprint):
        // only one active (unresolved) challenge per user/contact/device combo.
        // PostgreSQL / SQLite: enforced directly below.
        // MySQL: no partial/filtered unique indexes, so the same invariant is
        // enforced through an `active_key` generated column that is NULL once
        // the challenge is resolved (MySQL allows unlimited NULLs in a unique
        // index) plus a unique index on it.
        if (DB::getDriverName() !== 'mysql') {
            DB::statement(
                'CREATE UNIQUE INDEX login_otp_challenges_active_unique '.
                    'ON login_otp_challenges (user_id, contact_id, device_id) WHERE resolved_at IS NULL'
            );
        } else {
            Schema::table('login_otp_challenges', function (Blueprint $table): void {
                $table->string('active_key', 300)
                    ->storedAs("IF(`resolved_at` IS NULL, CONCAT_WS('-', `user_id`, `contact_id`, `device_id`), NULL)");
            });

            Schema::table('login_otp_challenges', function (Blueprint $table): void {
                $table->unique('active_key', 'login_otp_challenges_active_unique');
            });
        }

        // for logging in a new device; after verifying, check if the contact is still unverified and
        // mark it as verified
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            // The column cannot be dropped while the unique index depends on it,
            // so the index goes first.
            Schema::table('login_otp_challenges', function (Blueprint $table): void {
                $table->dropUnique('login_otp_challenges_active_unique');
                $table->dropColumn('active_key');
            });
        }

        Schema::dropIfExists('login_otp_challenges');
    }
};
