<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // R4.2.10, R7.5: events of the batch itself, the fifth source of the domain log. What happens to a unit in a
        // batch (added, removed, moved, received, rejected, returned) is the unit's own timeline entry carrying the
        // batch id, as a slot's entries sit beside a request's own in request_unit_timeline.
        Schema::create('blood_batch_timeline', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('blood_batch_id')->constrained('blood_batches');
            $table->enum('action', [
                'CREATED',
                'UNITS_ADDED',
                'UNITS_REMOVED',
                'DISPATCHED',
                'RETURNED',
                'CLOSED',
                'CANCELLED',
            ]);
            $table->foreignUuid('recorded_by')->nullable()->constrained('bsf_staff_accounts');
            $table->text('description')->comment('system-generated summary of the event');
            $table->text('notes')->nullable()->comment('staff-provided note, when applicable');
            $table->json('details')->nullable()->comment('for example how many units were added');
            $table->timestamp('occured_at')->useCurrent()
                ->comment('may not always be the same time as when the user records it');
            $table->timestamp('created_at')->useCurrent();

            $table->index('occured_at', 'blood_batch_timeline_occured_at_index');
            $table->index(['blood_batch_id', 'occured_at'], 'blood_batch_timeline_batch_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_batch_timeline');
    }
};
