<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donor_claimed_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('donor_id')->constrained('donors')
                ->comment("donor's claim can be removed");
            $table->timestamp('claimed_on')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();

            $table->unique(['contact_id', 'donor_id']);
        });

        // once a user associated with a donor record is registered, all contacts that the donor
        // claimed that the user did not use in registration will be automatically claimed by the user
    }

    public function down(): void
    {
        Schema::dropIfExists('donor_claimed_contacts');
    }
};
