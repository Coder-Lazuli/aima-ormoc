<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->unique()->constrained('profiles');
            $table->enum('blood_type', ['A', 'B', 'AB', 'O'])->nullable();
            $table->enum('rh_factor', ['POSITIVE', 'NEGATIVE'])->nullable();
            $table->enum('deferral_status', ['TEMPORARY', 'INDEFINITE', 'PERMANENT'])->nullable();
            $table->foreignId('deferral_source_attempt_id')->nullable();
            $table->date('deferred_until')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->unsignedInteger('version')->default(1)->comment('OCC');
        });

        // A temporary deferral has its date, and nothing else has one.
        DB::statement("ALTER TABLE donors ADD CONSTRAINT donors_deferral_date_check CHECK ((COALESCE(deferral_status, 'NONE') = 'TEMPORARY') = (deferred_until IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('donors');
    }
};
