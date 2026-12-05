<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_drives', function (Blueprint $table) {
            $table->id();
            $table->string('venue_name');
            $table->decimal('venue_latitude', 9, 6);
            $table->decimal('venue_longitude', 9, 6);
            $table->string('complete_address')->comment('filled from geocoder result');
            $table->dateTime('start');
            $table->dateTime('end');
            $table->json('organization_partners')->nullable()->comment('now a field instead of a dedicated table');
            $table->string('banner_path')->nullable()->comment('optional cover photo, a path on the public disk');
            $table->foreignId('headed_by_verified_bsf')->constrained('bsf_verified');
            $table->foreignUuid('created_by')->constrained('bsf_staff_accounts')
                ->comment('must be ADMIN');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('bsf_staff_accounts')
                ->comment('must be ADMIN');
            $table->unsignedInteger('version')->default(1)->comment('OCC');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_drives');
    }
};
