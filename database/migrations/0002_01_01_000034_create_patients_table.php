<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patients', function (Blueprint $table) {
            $table->id()->comment('the patients a facility names on its own blood requests; never shared with another facility');
            $table->foreignId('bsf_verified_id')->constrained('bsf_verified');
            $table->string('last_name');
            $table->string('first_name');
            $table->string('middle_name', 100)->nullable();
            $table->string('suffix', 20)->nullable()->comment('generational only, as on a profile');
            $table->enum('sex', ['MALE', 'FEMALE']);
            $table->date('birthdate');
            $table->enum('blood_type', ['A', 'B', 'AB', 'O'])->nullable()
                ->comment('the type of the latest request that names them (R5.6); a patient has one blood type, so a new request of another type waits until an open one is closed');
            $table->enum('rh_factor', ['POSITIVE', 'NEGATIVE'])->nullable();
            $table->string('name')
                ->comment('first, middle, last and suffix as one line, derived on save: what the list sorts and searches and the requests show');
            $table->string('identity_key')
                ->comment('the four name parts, the sex and the birthdate, derived on save; the same key at a facility is the same patient');
            $table->timestamp('blocked_at')->nullable()
                ->comment('blocked: no longer offered or accepted for a new request; never deleted while a request names them');
            $table->timestamp('created_at')->useCurrent();
            $table->foreignUuid('created_by')->constrained('bsf_staff_accounts');
            $table->timestamp('updated_at')->useCurrent();
            $table->unsignedInteger('version')->default(1)->comment('OCC');

            $table->unique(['bsf_verified_id', 'identity_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patients');
    }
};
