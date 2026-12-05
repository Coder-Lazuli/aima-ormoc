<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')
                ->comment('null when is_system = 1');
            $table->enum('actor_role', [
                'APP_ADMINISTRATOR',
                'BLOOD_BANK_ADMINISTRATOR',
                'BLOOD_BANK_STAFF',
                'BLOOD_STATION_ADMINISTRATOR',
                'BLOOD_STATION_STAFF',
                'DONOR',
                'ALL',
            ])->nullable()->comment('hat the actor was wearing; null when is_system = 1');
            $table->boolean('is_system')->default(false)->comment('true for automated/system-triggered events');

            $table->string('subject_type')->nullable()->comment('table the subject belongs to, e.g. donors, blood_service_facilities, contacts');
            $table->unsignedBigInteger('subject_id')->nullable()->comment('paired with subject_type; nullable if no single entity applies');

            $table->foreignId('action_id')->constrained('audit_action_types');
            $table->text('description')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
            $table->index('actor_id');
            $table->index('action_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audits');
    }
};
