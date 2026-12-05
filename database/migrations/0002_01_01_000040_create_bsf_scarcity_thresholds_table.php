<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bsf_scarcity_thresholds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bsf_verified_id')->constrained('bsf_verified');
            $table->enum('type', ['A', 'B', 'AB', 'O']);
            $table->enum('rh_factor', ['POSITIVE', 'NEGATIVE']);
            $table->enum('component', ['WHOLE_BLOOD', 'PACKED_RBC', 'PLATELETS', 'FRESH_FROZEN_PLASMA']);
            $table->integer('threshold')->default(0);
            // R3.1 auto-provisions these rows at facility verification, and the
            // facility has no bsf_staff_accounts rows at that point (R3.3 creates
            // them afterwards). R5.4 restricts *configuring* a threshold to an
            // ADMINISTRATOR, so a provisioned-but-never-configured row has no
            // author and must be allowed to carry NULL.
            $table->foreignUuid('updated_by')->nullable()->constrained('bsf_staff_accounts')
                ->comment('only BSF ADMIN');
            $table->timestamp('updated_at')->useCurrent();
            $table->unique(
                ['bsf_verified_id', 'type', 'rh_factor', 'component'],
                'bsf_scarcity_thresholds_index_4'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bsf_scarcity_thresholds');
    }
};
