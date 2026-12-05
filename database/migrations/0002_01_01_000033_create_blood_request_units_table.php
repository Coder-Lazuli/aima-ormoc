<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_request_units', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('blood_request_id')->constrained('blood_requests');
            $table->enum('component', ['WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA'])
                ->comment('a request for multiple components');
            $table->enum('status', [
                'PENDING',
                'SCREENING_UNIT',
                'READY_FOR_PICKUP',
                'TRANSFERRED_OUT_OF_SYS',
                'IN_TRANSIT',
                'ON_SITE',
                'ISSUED',
                'CANCELLED',
            ])->default('PENDING');
            $table->foreignId('handling_bsf_verified_id')->nullable()->constrained('bsf_verified');
            $table->timestamp('created_at')->useCurrent()
                ->comment('allow for future feature to add units of existing request');
            $table->timestamp('updated_at')->useCurrent();
            $table->unsignedInteger('version')->default(1)->comment('OCC');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_request_units');
    }
};
