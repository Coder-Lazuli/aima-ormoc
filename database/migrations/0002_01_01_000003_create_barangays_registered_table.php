<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('barangays_registered', function (Blueprint $table) {
            $table->id();
            $table->foreignId('citymunicipality_id')->constrained('citiesmunicipalities_registered');
            $table->string('name');
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->timestamp('created_at')->useCurrent();

            // R2.8: a barangay name is only unique within its city/municipality.
            $table->unique(['citymunicipality_id', 'name'], 'barangays_registered_city_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('barangays_registered');
    }
};
