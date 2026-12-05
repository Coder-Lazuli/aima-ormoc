<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('citiesmunicipalities_registered', function (Blueprint $table) {
            $table->id();
            $table->foreignId('province_id')->constrained('provinces_registered');
            $table->string('name');
            $table->timestamp('created_at')->useCurrent();

            // R2.8: a city/municipality name is only unique within its province.
            $table->unique(['province_id', 'name'], 'citiesmunicipalities_registered_province_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('citiesmunicipalities_registered');
    }
};
