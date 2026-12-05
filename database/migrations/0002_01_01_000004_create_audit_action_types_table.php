<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_action_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique()->comment('CONTACT_VERIFIED, FACILITY_UPDATED, DEVICE_TRUSTED, etc.');
            $table->string('category')->nullable()->comment('account, security, facility, contact - for grouping in a UI');
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->boolean('contains_personal_info')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_action_types');
    }
};
